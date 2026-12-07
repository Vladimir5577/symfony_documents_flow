<?php

declare(strict_types=1);

namespace App\Service\OnlyOffice;

/** Бланк протокола (форма из приложения № 11 к инструкции по делопроизводству). Файл protocol.docx правится руками. Вызывающий удаляет путь. */
final class ProtocolBlank
{
    public static function create(): ?string
    {
        $source = __DIR__ . '/protocol.docx';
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
