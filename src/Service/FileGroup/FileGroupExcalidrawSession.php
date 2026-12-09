<?php

declare(strict_types=1);

namespace App\Service\FileGroup;

/**
 * Уведомляет WebSocket-релей Excalidraw об отзыве прав или удалении файла.
 * Best-effort: если релей недоступен, сокет всё равно закроется на ближайшей перепроверке доступа.
 */
final class FileGroupExcalidrawSession
{
    private const RELAY_BASE_URL = 'http://file_editors_excalidraw_onlyoffice_and_other:3010';

    private bool $unreachable = false;

    /** @param list<int> $userIds */
    public function dropUsers(int $groupId, int $fileId, array $userIds, string $authorizationHeader): void
    {
        if ($userIds === [] || $authorizationHeader === '') {
            return;
        }
        $this->postRevoke($groupId, $fileId, ['userIds' => array_values($userIds)], $authorizationHeader);
    }

    public function dropRoom(int $groupId, int $fileId, string $authorizationHeader): void
    {
        if ($authorizationHeader === '') {
            return;
        }
        $this->postRevoke($groupId, $fileId, ['closeRoom' => true], $authorizationHeader);
    }

    /** @param array<string, mixed> $body */
    private function postRevoke(int $groupId, int $fileId, array $body, string $authorizationHeader): void
    {
        if ($this->unreachable) {
            return;
        }
        $payload = json_encode($body);
        if ($payload === false) {
            return;
        }
        $url = sprintf(
            '%s/excalidraw/file-groups/%d/files/%d/revoke',
            self::RELAY_BASE_URL,
            $groupId,
            $fileId,
        );
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [
                    'Content-Type: application/json',
                    'Authorization: ' . $authorizationHeader,
                    'Content-Length: ' . strlen($payload),
                ]),
                'content' => $payload,
                'timeout' => 2,
                'ignore_errors' => true,
            ],
        ]);
        if (@file_get_contents($url, false, $context) === false) {
            $this->unreachable = true;
        }
    }
}
