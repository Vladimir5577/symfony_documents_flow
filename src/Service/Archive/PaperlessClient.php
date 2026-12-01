<?php

declare(strict_types=1);

namespace App\Service\Archive;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * HTTP-клиент Paperless-ngx (архив документов).
 *
 * Запросы группы идут с токеном её служебного пользователя — Paperless сам
 * отрезает чужие документы и теги. Токен администратора нужен только для
 * заведения групп и общего справочника типов документов.
 *
 * Любой сбой связи или неожиданный ответ — PaperlessException; 404 на документ
 * превращается в null, чтобы контроллер отдал «не найдено», а не 502.
 */
final class PaperlessClient
{
    /** Права служебного пользователя группы. Удаление гейтит Symfony (только админ архива). */
    private const GROUP_PERMISSIONS = [
        'view_document', 'add_document', 'change_document', 'delete_document',
        'view_tag', 'add_tag', 'change_tag',
        'view_documenttype',
        'view_correspondent',
        'view_paperlesstask',
    ];

    private const LIST_FIELDS = 'id,title,created,added,document_type,tags,original_file_name,mime_type,page_count,archived_file_name';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        private readonly string $adminToken,
    ) {
    }

    /**
     * @param array<string, scalar> $query фильтры Paperless (query, page, tags__id__all, …)
     *
     * @return array{count: int, results: list<array<string, mixed>>}
     */
    public function listDocuments(string $token, array $query): array
    {
        $data = $this->json($token, 'GET', '/api/documents/', [
            'query' => $query + ['fields' => self::LIST_FIELDS],
        ]);

        return ['count' => (int) ($data['count'] ?? 0), 'results' => $data['results'] ?? []];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDocument(string $token, int $id): ?array
    {
        return $this->jsonOrNull($token, 'GET', '/api/documents/' . $id . '/', [
            'query' => ['fields' => self::LIST_FIELDS],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    public function updateDocument(string $token, int $id, array $data): ?array
    {
        if ($this->jsonOrNull($token, 'PATCH', '/api/documents/' . $id . '/', ['json' => $data]) === null) {
            return null;
        }

        return $this->getDocument($token, $id);
    }

    /** Документ уходит в корзину Paperless (по умолчанию чистится через 30 дней). */
    public function deleteDocument(string $token, int $id): bool
    {
        $response = $this->request($token, 'DELETE', '/api/documents/' . $id . '/');
        $status = $this->status($response);
        if ($status === 404) {
            return false;
        }
        $this->assertOk($response, $status);

        return true;
    }

    /**
     * Файл документа: preview — архивная PDF-копия для просмотра, download — оригинал.
     * Тело не читается: контроллер отдаёт его потоком через stream().
     */
    public function openFile(string $token, int $id, bool $original): ?ResponseInterface
    {
        $path = $original ? '/download/' : '/preview/';
        $response = $this->request($token, 'GET', '/api/documents/' . $id . $path, [
            'query' => $original ? ['original' => 'true'] : [],
            'headers' => ['Accept' => '*/*'],
        ]);
        $status = $this->status($response);
        // На файл чужого документа Paperless отвечает 403, а не 404, как на сам документ.
        if ($status === 404 || $status === 403) {
            return null;
        }
        $this->assertOk($response, $status);

        return $response;
    }

    /**
     * @return \Generator<string>
     */
    public function stream(ResponseInterface $response): \Generator
    {
        foreach ($this->httpClient->stream($response) as $chunk) {
            yield $chunk->getContent();
        }
    }

    /**
     * @param int[] $tagIds
     *
     * @return string id задачи обработки
     */
    public function uploadDocument(
        string $token,
        UploadedFile $file,
        ?string $title,
        ?int $documentTypeId,
        array $tagIds,
        ?string $created,
    ): string {
        $fields = [
            'document' => DataPart::fromPath(
                $file->getPathname(),
                $file->getClientOriginalName(),
                $file->getClientMimeType() ?: 'application/octet-stream',
            ),
        ];
        if ($title !== null) {
            $fields['title'] = $title;
        }
        if ($documentTypeId !== null) {
            $fields['document_type'] = (string) $documentTypeId;
        }
        if ($created !== null) {
            $fields['created'] = $created;
        }
        // Одинаковое имя поля повторяется: список одноэлементных массивов.
        foreach ($tagIds as $tagId) {
            $fields[] = ['tags' => (string) $tagId];
        }

        $form = new FormDataPart($fields);
        // Без Content-Length тело уходит chunked, и Django в Paperless видит пустую
        // форму («No file was submitted»). Длину считаем отдельным проходом, чтобы
        // не держать файл до 50 МБ в памяти строкой.
        $length = 0;
        foreach ($form->bodyToIterable() as $chunk) {
            $length += \strlen($chunk);
        }
        $data = $this->json($token, 'POST', '/api/documents/post_document/', [
            'headers' => [...$form->getPreparedHeaders()->toArray(), 'Content-Length: ' . $length],
            'body' => $form->bodyToIterable(),
        ]);

        if (!is_string($data) || $data === '') {
            throw new PaperlessException('Paperless не вернул id задачи');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTask(string $token, string $taskId): ?array
    {
        $data = $this->json($token, 'GET', '/api/tasks/', ['query' => ['task_id' => $taskId]]);
        $rows = $data['results'] ?? $data;

        return is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTags(string $token): array
    {
        return $this->json($token, 'GET', '/api/tags/', [
            'query' => ['page_size' => 1000, 'ordering' => 'name', 'fields' => 'id,name,color'],
        ])['results'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function createTag(string $token, string $name): array
    {
        return $this->json($token, 'POST', '/api/tags/', ['json' => ['name' => $name]]);
    }

    /**
     * Типы документов общие для всех групп. Читаем админским токеном, чтобы
     * список не зависел от прав конкретной группы.
     *
     * @return list<array<string, mixed>>
     */
    public function listDocumentTypes(): array
    {
        return $this->json($this->adminToken, 'GET', '/api/document_types/', [
            'query' => ['page_size' => 1000, 'ordering' => 'name', 'fields' => 'id,name'],
        ])['results'] ?? [];
    }

    /**
     * owner = null — иначе тип принадлежал бы администратору и группы его не видели бы.
     *
     * @return array<string, mixed>
     */
    public function createDocumentType(string $name): array
    {
        return $this->json($this->adminToken, 'POST', '/api/document_types/', [
            'json' => ['name' => $name, 'owner' => null],
        ]);
    }

    public function deleteDocumentType(int $id): bool
    {
        $response = $this->request($this->adminToken, 'DELETE', '/api/document_types/' . $id . '/');
        $status = $this->status($response);
        if ($status === 404) {
            return false;
        }
        $this->assertOk($response, $status);

        return true;
    }

    /**
     * Заводит в Paperless группу и служебного пользователя в ней, возвращает его токен.
     * Пароль случайный и нигде не хранится: нужен только чтобы один раз получить токен.
     * Если шаг упал — созданное на предыдущих шагах удаляется.
     *
     * @return array{groupId: int, userId: int, token: string}
     */
    public function provisionGroup(): array
    {
        $username = 'archive_' . bin2hex(random_bytes(6));
        $password = bin2hex(random_bytes(24));

        $group = $this->json($this->adminToken, 'POST', '/api/groups/', [
            'json' => ['name' => $username, 'permissions' => self::GROUP_PERMISSIONS],
        ]);
        $groupId = (int) $group['id'];

        try {
            $user = $this->json($this->adminToken, 'POST', '/api/users/', [
                'json' => ['username' => $username, 'password' => $password, 'groups' => [$groupId], 'is_active' => true],
            ]);
            $userId = (int) $user['id'];
        } catch (PaperlessException $e) {
            $this->quietDelete('/api/groups/' . $groupId . '/');
            throw $e;
        }

        try {
            $token = $this->json('', 'POST', '/api/token/', [
                'json' => ['username' => $username, 'password' => $password],
            ])['token'] ?? null;
            if (!is_string($token) || $token === '') {
                throw new PaperlessException('Paperless не выдал токен');
            }
        } catch (PaperlessException $e) {
            $this->quietDelete('/api/users/' . $userId . '/');
            $this->quietDelete('/api/groups/' . $groupId . '/');
            throw $e;
        }

        return ['groupId' => $groupId, 'userId' => $userId, 'token' => $token];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $token, string $method, string $path, array $options = []): ResponseInterface
    {
        $headers = ['Accept' => 'application/json; version=10'];
        if ($token !== '') {
            $headers['Authorization'] = 'Token ' . $token;
        }
        $options['headers'] = ($options['headers'] ?? []) + $headers;

        try {
            return $this->httpClient->request($method, rtrim($this->baseUrl, '/') . $path, $options);
        } catch (ExceptionInterface $e) {
            throw new PaperlessException('Paperless недоступен: ' . $e->getMessage(), 0, $e);
        }
    }

    private function status(ResponseInterface $response): int
    {
        try {
            return $response->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw new PaperlessException('Paperless недоступен: ' . $e->getMessage(), 0, $e);
        }
    }

    private function assertOk(ResponseInterface $response, int $status): void
    {
        if ($status === 400) {
            throw new PaperlessValidationException($response->getContent(false));
        }
        if ($status >= 300) {
            throw new PaperlessException(sprintf(
                'Paperless ответил %d на %s %s',
                $status,
                $response->getInfo('http_method'),
                $response->getInfo('url'),
            ));
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function json(string $token, string $method, string $path, array $options = []): mixed
    {
        $response = $this->request($token, $method, $path, $options);
        $this->assertOk($response, $this->status($response));

        try {
            $content = $response->getContent();
        } catch (ExceptionInterface $e) {
            throw new PaperlessException('Paperless недоступен: ' . $e->getMessage(), 0, $e);
        }

        return $content === '' ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>|null
     */
    private function jsonOrNull(string $token, string $method, string $path, array $options = []): ?array
    {
        $response = $this->request($token, $method, $path, $options);
        $status = $this->status($response);
        if ($status === 404) {
            return null;
        }
        $this->assertOk($response, $status);

        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function quietDelete(string $path): void
    {
        try {
            $this->status($this->request($this->adminToken, 'DELETE', $path));
        } catch (PaperlessException) {
            // откат по возможности: Paperless и так уже ответил ошибкой
        }
    }
}
