<?php

declare(strict_types=1);

namespace App\Service\OnlyOffice;

/** Бланк приказа. Файл order.docx правится руками. Вызывающий удаляет путь. */
final class OrderBlank
{
    public static function create(): ?string
    {
        $source = __DIR__ . '/order.docx';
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
