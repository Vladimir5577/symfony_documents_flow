<?php

declare(strict_types=1);

namespace App\Tests\Service\FileGroup;

use App\Service\FileGroup\OfficeFileName;
use PHPUnit\Framework\TestCase;

final class OfficeFileNameTest extends TestCase
{
    public function testSuffixWhenNameTaken(): void
    {
        $taken = ['без названия.docx' => true];

        self::assertSame('Без названия.docx', OfficeFileName::allocate('Без названия', 'docx', []));
        self::assertSame('Без названия (2).docx', OfficeFileName::allocate('Без названия.docx', 'docx', $taken));
        self::assertNull(OfficeFileName::allocate('Договор.pdf', 'docx', []));
        self::assertNull(OfficeFileName::allocate('a/b', 'xlsx', []));
    }
}
