<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Archive;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Archive\ArchiveGroup;
use App\Entity\Archive\ArchiveMember;
use App\Entity\Archive\ArchiveUpload;
use App\Entity\User\User;
use App\Enum\Archive\ArchiveRole;
use App\Repository\Archive\ArchiveGroupRepository;
use App\Repository\Archive\ArchiveMemberRepository;
use App\Repository\Archive\ArchiveUploadRepository;
use App\Service\Archive\ArchivePresenter;
use App\Service\Archive\PaperlessClient;
use App\Service\Archive\PaperlessException;
use App\Service\Archive\PaperlessValidationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Архив документов (Paperless) глазами участника группы.
 *
 * Права: читатель ищет и скачивает, сотрудник ещё загружает и правит описание и
 * теги, удаляет только ROLE_ARCHIVE_ADMIN (он же видит все группы). Каждый запрос
 * к Paperless идёт с токеном группы — чужие документы он не отдаст и сам.
 */
#[Route('/spa/api/archive')]
final class ArchiveController extends AbstractController
{
    private const PAGE_SIZE = 25;

    private const SORTS = [
        'created' => 'created',
        '-created' => '-created',
        'added' => 'added',
        '-added' => '-added',
        'title' => 'title',
        '-title' => '-title',
    ];

    public function __construct(
        private readonly ArchiveGroupRepository $groupRepo,
        private readonly ArchiveMemberRepository $memberRepo,
        private readonly ArchiveUploadRepository $uploadRepo,
        private readonly PaperlessClient $paperless,
        private readonly ArchivePresenter $presenter,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/groups', name: 'spa_api_archive_groups', methods: ['GET'])]
    public function groups(#[CurrentUser] User $user): JsonResponse
    {
        if ($this->isGranted('ROLE_ARCHIVE_ADMIN')) {
            $items = array_map(
                fn (ArchiveGroup $group): array => $this->presenter->presentGroup($group),
                $this->groupRepo->findAllOrdered(),
            );
        } else {
            $items = array_map(
                fn (ArchiveMember $member): array => $this->presenter->presentGroup($member->getGroup(), $member->getRole()),
                $this->memberRepo->findByUser($user),
            );
        }

        return $this->json(['items' => $items, 'isAdmin' => $this->isGranted('ROLE_ARCHIVE_ADMIN')]);
    }

    #[Route('/document-types', name: 'spa_api_archive_document_types', methods: ['GET'])]
    public function documentTypes(): Response
    {
        return $this->paperlessCall(fn (): JsonResponse => $this->json([
            'items' => array_map(
                static fn (array $type): array => ['id' => (int) $type['id'], 'name' => (string) $type['name']],
                $this->paperless->listDocumentTypes(),
            ),
        ]));
    }

    #[Route('/groups/{id}/tags', name: 'spa_api_archive_tags', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function tags(int $id, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, false);
        if ($error !== null) {
            return $error;
        }

        return $this->paperlessCall(fn (): JsonResponse => $this->json([
            'items' => array_map(
                static fn (array $tag): array => ['id' => (int) $tag['id'], 'name' => (string) $tag['name'], 'color' => $tag['color'] ?? null],
                $this->paperless->listTags($group->getPaperlessToken()),
            ),
        ]));
    }

    #[Route('/groups/{id}/tags', name: 'spa_api_archive_tags_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function createTag(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, true);
        if ($error !== null) {
            return $error;
        }

        $payload = json_decode((string) $request->getContent(), true);
        $name = is_array($payload) && is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        if ($name === '') {
            return $this->json(['error' => SpaApiError::ARCHIVE_TAG_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        return $this->paperlessCall(function () use ($group, $name): JsonResponse {
            $tag = $this->paperless->createTag($group->getPaperlessToken(), mb_substr($name, 0, 128));

            return $this->json(['id' => (int) $tag['id'], 'name' => (string) $tag['name'], 'color' => $tag['color'] ?? null], Response::HTTP_CREATED);
        });
    }

    #[Route('/groups/{id}/documents', name: 'spa_api_archive_documents', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function documents(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, false);
        if ($error !== null) {
            return $error;
        }

        $q = trim((string) $request->query->get('q', ''));
        $page = max(1, $request->query->getInt('page', 1));
        $query = [
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'ordering' => self::SORTS[(string) $request->query->get('sort')] ?? '-created',
        ];
        if ($q !== '') {
            // С query Paperless сортирует по релевантности и добавляет подсветку.
            $query['query'] = $q;
            unset($query['ordering']);
        }
        if (($typeId = $request->query->getInt('documentTypeId')) > 0) {
            $query['document_type__id__in'] = $typeId;
        }
        $tagIds = $this->intList((string) $request->query->get('tagIds', ''));
        if ($tagIds !== []) {
            $query['tags__id__all'] = implode(',', $tagIds);
        }
        foreach (['createdFrom' => 'created__date__gte', 'createdTo' => 'created__date__lte'] as $param => $filter) {
            $date = (string) $request->query->get($param, '');
            if ($date !== '' && \DateTimeImmutable::createFromFormat('!Y-m-d', $date) !== false) {
                $query[$filter] = $date;
            }
        }

        return $this->paperlessCall(function () use ($group, $query, $page): JsonResponse {
            $result = $this->paperless->listDocuments($group->getPaperlessToken(), $query);
            $uploads = $this->uploadRepo->findByDocumentIds(
                $group,
                array_map(static fn (array $doc): int => (int) $doc['id'], $result['results']),
            );

            return $this->json([
                'items' => array_map(
                    fn (array $doc): array => $this->presenter->presentDocument($doc, $uploads[(int) $doc['id']] ?? null),
                    $result['results'],
                ),
                'total' => $result['count'],
                'page' => $page,
                'pageSize' => self::PAGE_SIZE,
            ]);
        });
    }

    #[Route('/groups/{id}/documents/{docId}', name: 'spa_api_archive_document', requirements: ['id' => '\d+', 'docId' => '\d+'], methods: ['GET'])]
    public function document(int $id, int $docId, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, false);
        if ($error !== null) {
            return $error;
        }

        return $this->paperlessCall(function () use ($group, $docId): JsonResponse {
            $doc = $this->paperless->getDocument($group->getPaperlessToken(), $docId);
            if ($doc === null) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }

            return $this->json($this->presentOne($group, $doc));
        });
    }

    #[Route('/groups/{id}/documents/{docId}', name: 'spa_api_archive_document_update', requirements: ['id' => '\d+', 'docId' => '\d+'], methods: ['PATCH'])]
    public function update(int $id, int $docId, Request $request, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, true);
        if ($error !== null) {
            return $error;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $data = [];
        if (array_key_exists('title', $payload)) {
            $title = is_string($payload['title']) ? trim($payload['title']) : '';
            if ($title === '') {
                return $this->json(['error' => SpaApiError::ARCHIVE_TITLE_REQUIRED], Response::HTTP_BAD_REQUEST);
            }
            $data['title'] = mb_substr($title, 0, 128);
        }
        if (array_key_exists('documentTypeId', $payload)) {
            $data['document_type'] = is_int($payload['documentTypeId']) ? $payload['documentTypeId'] : null;
        }
        if (array_key_exists('tagIds', $payload)) {
            $data['tags'] = is_array($payload['tagIds']) ? array_values(array_filter($payload['tagIds'], 'is_int')) : [];
        }
        if (array_key_exists('created', $payload)) {
            $created = is_string($payload['created']) ? $payload['created'] : '';
            if (\DateTimeImmutable::createFromFormat('!Y-m-d', $created) === false) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DATE_INVALID], Response::HTTP_BAD_REQUEST);
            }
            $data['created'] = $created;
        }
        if ($data === []) {
            return $this->json(['error' => SpaApiError::UPDATE_FIELDS_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        return $this->paperlessCall(function () use ($group, $docId, $data): JsonResponse {
            $doc = $this->paperless->updateDocument($group->getPaperlessToken(), $docId, $data);
            if ($doc === null) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }

            return $this->json($this->presentOne($group, $doc));
        });
    }

    #[Route('/groups/{id}/documents/{docId}', name: 'spa_api_archive_document_delete', requirements: ['id' => '\d+', 'docId' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id, int $docId, #[CurrentUser] User $user): Response
    {
        if (!$this->isGranted('ROLE_ARCHIVE_ADMIN')) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }
        [$group, $error] = $this->access($id, $user, true);
        if ($error !== null) {
            return $error;
        }

        return $this->paperlessCall(function () use ($group, $docId): JsonResponse {
            if (!$this->paperless->deleteDocument($group->getPaperlessToken(), $docId)) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }

            return $this->json(['success' => true]);
        });
    }

    /**
     * Файл документа потоком. По умолчанию — PDF для просмотра (inline),
     * ?original=1 — исходный файл на скачивание.
     */
    #[Route('/groups/{id}/documents/{docId}/file', name: 'spa_api_archive_document_file', requirements: ['id' => '\d+', 'docId' => '\d+'], methods: ['GET'])]
    public function documentFile(int $id, int $docId, Request $request, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, false);
        if ($error !== null) {
            return $error;
        }

        $original = $request->query->getBoolean('original');

        return $this->paperlessCall(function () use ($group, $docId, $original): Response {
            $upstream = $this->paperless->openFile($group->getPaperlessToken(), $docId, $original);
            if ($upstream === null) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }

            $headers = $upstream->getHeaders(false);
            $response = new StreamedResponse(function () use ($upstream): void {
                foreach ($this->paperless->stream($upstream) as $chunk) {
                    echo $chunk;
                    flush();
                }
            });
            $response->headers->set('Content-Type', $headers['content-type'][0] ?? 'application/octet-stream');
            if (isset($headers['content-length'][0])) {
                $response->headers->set('Content-Length', $headers['content-length'][0]);
            }
            if (isset($headers['content-disposition'][0])) {
                $response->headers->set('Content-Disposition', $headers['content-disposition'][0]);
            }
            $response->headers->set('Cache-Control', 'max-age=0, private');

            return $response;
        });
    }

    /**
     * Загрузка файла. Paperless обрабатывает его асинхронно (OCR), поэтому в ответ —
     * запись загрузки со статусом pending; готовность смотреть через GET .../uploads.
     */
    #[Route('/groups/{id}/documents', name: 'spa_api_archive_upload', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function upload(int $id, Request $request, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, true);
        if ($error !== null) {
            return $error;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->json(['error' => SpaApiError::FILE_NOT_PROVIDED], Response::HTTP_BAD_REQUEST);
        }

        $title = trim((string) $request->request->get('title', ''));
        $typeId = $request->request->getInt('documentTypeId');
        $created = (string) $request->request->get('created', '');
        if ($created !== '' && \DateTimeImmutable::createFromFormat('!Y-m-d', $created) === false) {
            return $this->json(['error' => SpaApiError::ARCHIVE_DATE_INVALID], Response::HTTP_BAD_REQUEST);
        }

        return $this->paperlessCall(function () use ($group, $user, $file, $title, $typeId, $created, $request): JsonResponse {
            $taskId = $this->paperless->uploadDocument(
                $group->getPaperlessToken(),
                $file,
                $title !== '' ? mb_substr($title, 0, 128) : null,
                $typeId > 0 ? $typeId : null,
                $this->intList((string) $request->request->get('tagIds', '')),
                $created !== '' ? $created : null,
            );

            $upload = (new ArchiveUpload())
                ->setGroup($group)
                ->setUser($user)
                ->setTaskId($taskId)
                ->setOriginalName(mb_substr($file->getClientOriginalName(), 0, 255));
            $this->em->persist($upload);
            $this->em->flush();

            return $this->json($this->presenter->presentUpload($upload), Response::HTTP_CREATED);
        });
    }

    /**
     * Загрузки в обработке и свои упавшие за сутки. Заодно спрашивает у Paperless
     * статус ещё не готовых — фронт дёргает это раз в несколько секунд, пока
     * список не пуст.
     */
    #[Route('/groups/{id}/uploads', name: 'spa_api_archive_uploads', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function uploads(int $id, #[CurrentUser] User $user): Response
    {
        [$group, $error] = $this->access($id, $user, false);
        if ($error !== null) {
            return $error;
        }

        return $this->paperlessCall(function () use ($group, $user): JsonResponse {
            $finished = [];
            $visible = [];
            foreach ($this->uploadRepo->findVisibleInProgress($group, $user) as $upload) {
                if ($upload->isPending()) {
                    $this->refresh($group, $upload);
                }
                if ($upload->getDocumentId() !== null) {
                    $finished[] = $upload;
                } elseif ($upload->isPending() || $upload->getUser() === $user) {
                    $visible[] = $upload;
                }
            }
            $this->em->flush();

            return $this->json([
                'items' => array_map(fn (ArchiveUpload $u): array => $this->presenter->presentUpload($u), $visible),
                // Готовые за этот опрос — фронту сигнал перечитать список документов.
                'finished' => count($finished),
            ]);
        });
    }

    private function refresh(ArchiveGroup $group, ArchiveUpload $upload): void
    {
        $task = $this->paperless->getTask($group->getPaperlessToken(), $upload->getTaskId());
        if ($task === null) {
            return;
        }

        $result = is_array($task['result_data'] ?? null) ? $task['result_data'] : [];
        $status = (string) ($task['status'] ?? '');

        if ($status === 'success' && isset($result['document_id'])) {
            $upload->setDocumentId((int) $result['document_id']);
        } elseif ($status === 'failure' || $status === 'revoked') {
            // Текст ошибки Paperless не отдаём: в сообщении о дубликате он называет
            // документ, который может лежать в чужой группе.
            $upload->markFailed(isset($result['duplicate_of']) || str_contains((string) ($result['error_type'] ?? ''), 'Duplicate')
                ? 'Такой файл уже есть в архиве'
                : 'Не удалось обработать файл');
        }
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return array<string, mixed>
     */
    private function presentOne(ArchiveGroup $group, array $doc): array
    {
        $uploads = $this->uploadRepo->findByDocumentIds($group, [(int) $doc['id']]);

        return $this->presenter->presentDocument($doc, $uploads[(int) $doc['id']] ?? null);
    }

    /**
     * Группа и право на действие. Админ архива проходит в любую группу.
     *
     * @return array{0: ArchiveGroup, 1: null}|array{0: null, 1: JsonResponse}
     */
    private function access(int $groupId, User $user, bool $needEditor): array
    {
        $group = $this->groupRepo->find($groupId);
        if ($group === null) {
            return [null, $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND)];
        }

        if ($this->isGranted('ROLE_ARCHIVE_ADMIN')) {
            return [$group, null];
        }

        $member = $this->memberRepo->findOneByGroupAndUser($group, $user);
        if ($member === null) {
            // Чужая группа выглядит как несуществующая.
            return [null, $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND)];
        }
        if ($needEditor && $member->getRole() !== ArchiveRole::EDITOR) {
            return [null, $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN)];
        }

        return [$group, null];
    }

    /**
     * @param callable(): Response $call
     */
    private function paperlessCall(callable $call): Response
    {
        try {
            return $call();
        } catch (PaperlessValidationException $e) {
            return $this->json(['error' => SpaApiError::ARCHIVE_VALIDATION_FAILED, 'details' => json_decode($e->body, true)], Response::HTTP_BAD_REQUEST);
        } catch (PaperlessException) {
            return $this->json(['error' => SpaApiError::ARCHIVE_UNAVAILABLE], Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * @return int[]
     */
    private function intList(string $csv): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', $csv)),
            static fn (int $v): bool => $v > 0,
        )));
    }
}
