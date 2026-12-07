<?php

declare(strict_types=1);

namespace App\Service\OnlyOffice;

/**
 * Готовые docx-бланки. Файлы лежат рядом, правятся руками и отдаются без подстановок.
 * Вызывающий удаляет временный путь.
 */
final class DocxBlank
{
    /** @var array<string, array{file: string, type: string}> */
    private const TEMPLATES = [
        'order' => ['file' => 'order.docx', 'type' => 'Приказ'],
        'protocol' => ['file' => 'protocol.docx', 'type' => 'Протокол'],
        'directive' => ['file' => 'directive.docx', 'type' => 'Распоряжение'],
        'decision' => ['file' => 'decision.docx', 'type' => 'Решение'],
    ];

    public static function documentType(string $template): ?string
    {
        return self::TEMPLATES[$template]['type'] ?? null;
    }

    public static function create(string $template): ?string
    {
        $file = self::TEMPLATES[$template]['file'] ?? null;
        if ($file === null) {
            return null;
        }
        $source = __DIR__ . '/' . $file;
        if (!is_file($source)) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            return null;
        }
        $target = $path . '.docx';
        if (!@rename($path, $target)) {
            @unlink($path);

            return null;
        }
        if (!@copy($source, $target)) {
            @unlink($target);

            return null;
        }

        return $target;
    }
}
