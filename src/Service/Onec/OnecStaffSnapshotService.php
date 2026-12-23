<?php

declare(strict_types=1);

namespace App\Service\Onec;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Загрузка, сохранение и чтение JSON-снимков сотрудников из API 1С:ЗУП.
 *
 * Снимки хранятся в var/onec_staff/ (вне public/, в .gitignore):
 *   - employees_YYYY-MM-DD_HHMMSS.json — архивный снимок с датой выгрузки
 *   - latest.json                      — актуальный снимок для синхронизации
 */
final class OnecStaffSnapshotService
{
    private const string LATEST_FILENAME = 'latest.json';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%onec_staff_api_url%')]
        private readonly string $apiUrl,
        #[Autowire('%onec_staff_api_user%')]
        private readonly string $apiUser,
        #[Autowire('%onec_staff_api_password%')]
        private readonly string $apiPassword,
        #[Autowire('%onec_staff_storage_dir%')]
        private readonly string $storageDir,
    ) {
    }

    public function getStorageDir(): string
    {
        return $this->storageDir;
    }

    public function getLatestPath(): string
    {
        return rtrim($this->storageDir, '/') . '/' . self::LATEST_FILENAME;
    }

    public function checkVersion(): string
    {
        $this->assertConfigured();

        $url = rtrim($this->apiUrl, '/') . '/version';
        $response = $this->httpClient->request('GET', $url, [
            'auth_basic' => [$this->apiUser, $this->apiPassword],
            'timeout' => 15,
        ]);

        $statusCode = $response->getStatusCode();
        if ($statusCode !== 200) {
            throw new \RuntimeException(sprintf('1C API /version вернул HTTP %d.', $statusCode));
        }

        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return (string) ($data['version'] ?? 'unknown');
    }

    /**
     * Скачивает выгрузку /employees из 1С, валидирует JSON и атомарно сохраняет на диск.
     *
     * @return array{path: string, latestPath: string, date: string, count: int, sizeBytes: int}
     */
    public function fetchAndSave(int $keepLast = 10): array
    {
        $this->assertConfigured();

        $url = rtrim($this->apiUrl, '/') . '/employees';
        $response = $this->httpClient->request('GET', $url, [
            'auth_basic' => [$this->apiUser, $this->apiPassword],
            'timeout' => 60,
        ]);

        $statusCode = $response->getStatusCode();
        $rawContent = $response->getContent(false);
        if ($statusCode !== 200) {
            throw new \RuntimeException(sprintf(
                '1C API /employees вернул HTTP %d: %s',
                $statusCode,
                mb_substr($rawContent, 0, 500)
            ));
        }

        $decoded = $this->decodeAndValidate($rawContent);

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0770, true) && !is_dir($this->storageDir)) {
            throw new \RuntimeException(sprintf('Не удалось создать директорию %s.', $this->storageDir));
        }

        $exportDate = preg_replace('/[^0-9\-]/', '', $decoded['date']) ?: date('Y-m-d');
        $timestamp = (new \DateTimeImmutable())->format('His');
        $snapshotPath = sprintf('%s/employees_%s_%s.json', rtrim($this->storageDir, '/'), $exportDate, $timestamp);
        $latestPath = $this->getLatestPath();

        $this->writeAtomic($snapshotPath, $rawContent);
        $this->writeAtomic($latestPath, $rawContent);

        if ($keepLast > 0) {
            $this->pruneOldSnapshots($keepLast);
        }

        return [
            'path' => $snapshotPath,
            'latestPath' => $latestPath,
            'date' => $decoded['date'],
            'count' => count($decoded['employees']),
            'sizeBytes' => strlen($rawContent),
        ];
    }

    /**
     * Загружает и валидирует JSON-снимок из переданного пути или из latest.json.
     *
     * @return array{path: string, date: string, count: int, employees: list<array<string, mixed>>}
     */
    public function loadSnapshot(?string $filePath = null): array
    {
        $resolvedPath = $filePath !== null && trim($filePath) !== ''
            ? $filePath
            : $this->getLatestPath();

        if (!is_file($resolvedPath) || !is_readable($resolvedPath)) {
            throw new \RuntimeException(sprintf(
                'Файл снимка 1С не найден или недоступен для чтения: %s. Выполните app:onec:fetch-staff или передайте --file=...',
                $resolvedPath
            ));
        }

        $rawContent = file_get_contents($resolvedPath);
        if ($rawContent === false) {
            throw new \RuntimeException(sprintf('Не удалось прочитать файл: %s', $resolvedPath));
        }

        $decoded = $this->decodeAndValidate($rawContent);

        return [
            'path' => $resolvedPath,
            'date' => $decoded['date'],
            'count' => count($decoded['employees']),
            'employees' => $decoded['employees'],
        ];
    }

    /**
     * Активный сотрудник в 1С: оформлен (есть hireDate), не уволен (нет dismissalDate) и не архивный.
     *
     * @param array<string, mixed> $employee
     */
    public static function isActiveEmployee(array $employee): bool
    {
        return !empty($employee['hireDate'])
            && empty($employee['dismissalDate'])
            && empty($employee['archived']);
    }

    private function assertConfigured(): void
    {
        if (trim($this->apiUrl) === '' || trim($this->apiUser) === '' || trim($this->apiPassword) === '') {
            throw new \RuntimeException(
                'Не заданы параметры подключения к 1С API (ONEC_STAFF_API_URL, ONEC_STAFF_API_USER, ONEC_STAFF_API_PASSWORD).'
            );
        }
    }

    /**
     * @return array{date: string, count: int, employees: list<array<string, mixed>>}
     */
    private function decodeAndValidate(string $rawContent): array
    {
        try {
            $data = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Невалидный JSON в ответе/файле 1С: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($data) || !isset($data['employees']) || !is_array($data['employees'])) {
            throw new \RuntimeException('Неожиданная структура JSON 1С: отсутствует массив "employees".');
        }

        return [
            'date' => (string) ($data['date'] ?? ''),
            'count' => (int) ($data['count'] ?? count($data['employees'])),
            'employees' => array_values($data['employees']),
        ];
    }

    private function writeAtomic(string $targetPath, string $content): void
    {
        $tmpPath = $targetPath . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $content) === false) {
            throw new \RuntimeException(sprintf('Не удалось записать временный файл %s.', $tmpPath));
        }

        if (!@rename($tmpPath, $targetPath)) {
            @unlink($tmpPath);
            throw new \RuntimeException(sprintf('Не удалось переместить временный файл в %s.', $targetPath));
        }
    }

    private function pruneOldSnapshots(int $keepLast): void
    {
        $files = glob(rtrim($this->storageDir, '/') . '/employees_*.json');
        if ($files === false || count($files) <= $keepLast) {
            return;
        }

        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));

        foreach (array_slice($files, $keepLast) as $oldFile) {
            @unlink($oldFile);
        }
    }
}
