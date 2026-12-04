<?php

declare(strict_types=1);

namespace App\Service\FileGroup;

use App\Service\SpaApi\Documents\DocumentFileName;

/** Имя нового файла стола: то же правило, что у документа, плюс « (2)» если имя занято. */
final class OfficeFileName
{
    /**
     * @param array<string, true> $taken ключи — mb_strtolower полного имени
     */
    public static function allocate(string $requested, string $ext, array $taken): ?string
    {
        $ext = strtolower($ext);
        $title = DocumentFileName::title($requested, $ext, 180);
        if ($title === null || !isset(FileGroupStorage::OFFICE[$ext])) {
            return null;
        }

        for ($n = 1; $n < 1000; ++$n) {
            $stem = $n === 1 ? $title : $title . ' (' . $n . ')';
            $name = $stem . '.' . $ext;
            if (mb_strlen($name) > 255) {
                return null;
            }
            if (!isset($taken[mb_strtolower($name)])) {
                return $name;
            }
        }

        return null;
    }
}
