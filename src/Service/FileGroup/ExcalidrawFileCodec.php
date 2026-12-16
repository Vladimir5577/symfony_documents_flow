<?php

declare(strict_types=1);

namespace App\Service\FileGroup;

/**
 * Кодек стандартного формата .excalidraw (Excalidraw JSON v2).
 */
final class ExcalidrawFileCodec
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_ELEMENTS = 20000;

    /** Только сериализуемые настройки холста, без collaborators и эфемерного состояния. */
    private const ALLOWED_APP_STATE_KEYS = [
        'viewBackgroundColor',
        'gridSize',
        'gridStep',
        'gridModeEnabled',
    ];

    private const BLANK_JSON = '{"type":"excalidraw","version":2,"source":"pulse","elements":[],"appState":{},"files":{}}';

    public static function blank(): string
    {
        return self::BLANK_JSON;
    }

    public static function validateUpload(string $raw, int $maxBytes = self::MAX_BYTES): bool
    {
        if (strlen($raw) > $maxBytes) {
            return false;
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        if (!is_array($data) || array_is_list($data)) {
            return false;
        }

        if (isset($data['type']) && $data['type'] !== 'excalidraw') {
            return false;
        }

        if (!self::isValidElements($data['elements'] ?? null)) {
            return false;
        }

        if (array_key_exists('files', $data) && !self::isMapOrEmpty($data['files'])) {
            return false;
        }

        if (array_key_exists('appState', $data) && !self::isMapOrEmpty($data['appState'])) {
            return false;
        }

        return true;
    }

    /**
     * @return array{elements: list<mixed>, appState: object|array<string, mixed>, files: object|array<string, mixed>}
     */
    public static function decode(string $raw): array
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [
                'elements' => [],
                'appState' => new \stdClass(),
                'files' => new \stdClass(),
            ];
        }

        $elements = $data['elements'] ?? [];
        if (!is_array($elements)) {
            $elements = [];
        }

        $files = $data['files'] ?? new \stdClass();
        if ($files === [] || !is_array($files) || array_is_list($files)) {
            $files = new \stdClass();
        }

        $appState = self::sanitizeAppState($data['appState'] ?? null);

        return [
            'elements' => array_values($elements),
            'appState' => $appState === [] ? new \stdClass() : $appState,
            'files' => $files,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{ok: true, json: string}|array{ok: false, reason: 'invalid'|'too_large'}
     */
    public static function encode(array $payload, int $maxBytes = self::MAX_BYTES): array
    {
        $elements = $payload['elements'] ?? null;
        $files = $payload['files'] ?? [];
        $rawAppState = $payload['appState'] ?? [];
        if (
            !self::isValidElements($elements)
            || !self::isMapOrEmpty($files)
            || !self::isMapOrEmpty($rawAppState)
        ) {
            return ['ok' => false, 'reason' => 'invalid'];
        }
        $appState = self::sanitizeAppState($rawAppState);

        try {
            $json = json_encode(
                [
                    'type' => 'excalidraw',
                    'version' => 2,
                    'source' => 'pulse',
                    'elements' => array_values($elements),
                    'appState' => $appState === [] ? new \stdClass() : $appState,
                    'files' => $files === [] ? new \stdClass() : $files,
                ],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException) {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        if (strlen($json) > $maxBytes) {
            return ['ok' => false, 'reason' => 'too_large'];
        }

        return ['ok' => true, 'json' => $json];
    }

    /**
     * @return array<string, mixed>
     */
    private static function sanitizeAppState(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return [];
        }

        $clean = [];
        foreach (self::ALLOWED_APP_STATE_KEYS as $key) {
            if (array_key_exists($key, $raw)) {
                $clean[$key] = $raw[$key];
            }
        }

        return $clean;
    }

    private static function isValidElements(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= self::MAX_ELEMENTS;
    }

    private static function isMapOrEmpty(mixed $value): bool
    {
        return is_array($value) && (!array_is_list($value) || $value === []);
    }
}
