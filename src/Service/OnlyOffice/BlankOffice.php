<?php

declare(strict_types=1);

namespace App\Service\OnlyOffice;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

/** Пустой docx, xlsx, pptx или pdf во временном файле. Вызывающий удаляет путь. */
final class BlankOffice
{
    public static function create(string $format): ?string
    {
        return match ($format) {
            'docx' => self::docx(),
            'xlsx' => self::xlsx(),
            'pptx' => BlankPresentation::create(),
            'pdf' => BlankPdf::create(),
            default => null,
        };
    }

    private static function docx(): ?string
    {
        $target = self::target('docx');
        if ($target === null) {
            return null;
        }
        try {
            $phpWord = new PhpWord();
            $phpWord->addSection();
            IOFactory::createWriter($phpWord, 'Word2007')->save($target);
        } catch (\Throwable) {
            @unlink($target);

            return null;
        }

        return $target;
    }

    private static function xlsx(): ?string
    {
        $target = self::target('xlsx');
        if ($target === null) {
            return null;
        }
        try {
            $spreadsheet = new Spreadsheet();
            (new Xlsx($spreadsheet))->save($target);
            $spreadsheet->disconnectWorksheets();
        } catch (\Throwable) {
            @unlink($target);

            return null;
        }

        return $target;
    }

    private static function target(string $ext): ?string
    {
        $path = tempnam(sys_get_temp_dir(), $ext);
        if ($path === false) {
            return null;
        }
        $target = $path . '.' . $ext;
        if (!@rename($path, $target)) {
            @unlink($path);

            return null;
        }

        return $target;
    }
}
