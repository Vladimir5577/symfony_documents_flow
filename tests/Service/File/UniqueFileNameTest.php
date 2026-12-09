<?php

declare(strict_types=1);

namespace App\Tests\Service\File;

use App\Service\File\UniqueFileName;
use PHPUnit\Framework\TestCase;

final class UniqueFileNameTest extends TestCase
{
    public function testResolveFileNameIgnoresExtensionForDocumentFlow(): void
    {
        self::assertSame(
            'договор (1).docx',
            UniqueFileName::resolveFileName('договор.docx', ['ДОГОВОР.xlsx'], ignoreExtension: true),
        );
        self::assertSame(
            'договор (2).docx',
            UniqueFileName::resolveFileName('договор (1).docx', ['договор.pdf', 'Договор (1).docx'], ignoreExtension: true),
        );
    }

    public function testResolveFileNameAllowsDifferentExtensionsInFileGroups(): void
    {
        $taken = ['Отчёт.pdf', 'Отчёт.xlsx'];

        self::assertSame('Отчёт.docx', UniqueFileName::resolveFileName('Отчёт.docx', $taken));
        self::assertSame('отчёт (1).pdf', UniqueFileName::resolveFileName('отчёт.pdf', $taken));
        self::assertSame(
            'Отчёт (2).pdf',
            UniqueFileName::resolveFileName('Отчёт (1).pdf', ['Отчёт.pdf', 'Отчёт (1).pdf']),
        );
    }

    public function testResolveFileNameRespectsMaxLength(): void
    {
        $long = str_repeat('а', 250) . '.docx';
        $resolved = UniqueFileName::resolveFileName($long, [$long]);

        self::assertLessThanOrEqual(UniqueFileName::MAX_LENGTH, mb_strlen($resolved));
        self::assertStringEndsWith(' (1).docx', $resolved);
    }

    public function testResolveFolderNameKeepsDotsAndAppendsCounter(): void
    {
        self::assertSame('v1.0 (1)', UniqueFileName::resolveFolderName('v1.0', ['V1.0']));
        self::assertSame('Договоры (2)', UniqueFileName::resolveFolderName('Договоры', ['договоры', 'Договоры (1)']));
        self::assertSame('Архив', UniqueFileName::resolveFolderName('Архив', ['Договоры']));
    }

    public function testSanitizeAndRenameWithStoredExtension(): void
    {
        self::assertNull(UniqueFileName::sanitizeFileName('..'));
        self::assertSame('план.docx', UniqueFileName::sanitizeFileName("  пл/ан\n ", 'docx'));
        self::assertSame('Отчёт.финал.docx', UniqueFileName::renameWithStoredExtension('Отчёт.финал.DOCX', 'abc.docx'));
        self::assertNull(UniqueFileName::renameWithStoredExtension('Отчёт.pdf', 'abc.docx'));
        self::assertNull(UniqueFileName::renameWithStoredExtension('Схема.docx', 'abc.excalidraw'));
        self::assertSame('Схема.excalidraw', UniqueFileName::renameWithStoredExtension('Схема', 'abc.excalidraw'));
    }
}
