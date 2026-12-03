<?php

declare(strict_types=1);

namespace App\Service\SpaApi\Documents;

/** Отображаемое имя: расширение объекта в хранилище не меняется. */
final class DocumentFileName
{
    /** @var list<string> */
    private const OFFICE = ['docx', 'xlsx', 'pptx', 'pdf'];

    public static function officeExtension(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($ext, self::OFFICE, true) ? $ext : null;
    }

    /**
     * Имя без расширения. null — пусто, длиннее $max, служебные символы или чужое офисное расширение.
     */
    public static function title(string $requested, string $storedExt, int $max = 255): ?string
    {
        $storedExt = strtolower($storedExt);
        $name = trim($requested);
        if ($name === '' || $name === '.' || $name === '..' || $max < 1) {
            return null;
        }
        if (preg_match('/[\x00-\x1f\\\\\/]/', $name) === 1) {
            return null;
        }

        $suffix = '.' . $storedExt;
        if ($storedExt !== '' && str_ends_with(strtolower($name), $suffix)) {
            $name = rtrim(substr($name, 0, -strlen($suffix)));
        }
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }

        $dot = strrpos($name, '.');
        if ($dot !== false && $dot > 0) {
            $ext = strtolower(substr($name, $dot + 1));
            if (in_array($ext, self::OFFICE, true) && $ext !== $storedExt) {
                return null;
            }
        }
        if (mb_strlen($name) > $max) {
            return null;
        }

        return $name;
    }
}
