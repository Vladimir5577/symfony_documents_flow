<?php

declare(strict_types=1);

namespace App\Service\FileGroup;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

/**
 * Создаёт байты пустого файла для меню «+ Новый» в общих файлах.
 */
final class BlankFileFactory
{
    public static function createBytes(string $format): ?string
    {
        return match ($format) {
            FileGroupStorage::EXCALIDRAW_EXT => ExcalidrawFileCodec::blank(),
            'docx' => self::tempBytes('docx', static function (string $target): void {
                $phpWord = new PhpWord();
                $phpWord->addSection();
                IOFactory::createWriter($phpWord, 'Word2007')->save($target);
            }),
            'xlsx' => self::tempBytes('xlsx', static function (string $target): void {
                $spreadsheet = new Spreadsheet();
                (new Xlsx($spreadsheet))->save($target);
                $spreadsheet->disconnectWorksheets();
            }),
            'pptx' => self::readStatic(dirname(__DIR__) . '/OnlyOffice/blank.pptx'),
            'pdf' => self::readStatic(dirname(__DIR__) . '/OnlyOffice/blank.pdf'),
            default => null,
        };
    }

    private static function readStatic(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return $bytes === false ? null : $bytes;
    }

    /** @param callable(string): void $write */
    private static function tempBytes(string $ext, callable $write): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'fg' . $ext);
        if ($path === false) {
            return null;
        }
        $target = $path . '.' . $ext;
        if (!@rename($path, $target)) {
            @unlink($path);

            return null;
        }
        try {
            $write($target);
            $bytes = @file_get_contents($target);

            return $bytes === false ? null : $bytes;
        } catch (\Throwable) {
            return null;
        } finally {
            @unlink($target);
        }
    }
}
