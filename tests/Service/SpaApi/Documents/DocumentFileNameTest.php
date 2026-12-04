<?php

declare(strict_types=1);

namespace App\Tests\Service\SpaApi\Documents;

use App\Service\SpaApi\Documents\DocumentFileName;
use PHPUnit\Framework\TestCase;

final class DocumentFileNameTest extends TestCase
{
    public function testKeepsStoredExtension(): void
    {
        self::assertSame('docx', DocumentFileName::officeExtension('contract.DOCX'));
        self::assertNull(DocumentFileName::officeExtension('scan.jpg'));
        self::assertSame('Договор', DocumentFileName::title('  Договор.docx  ', 'docx'));
        self::assertSame('Договор', DocumentFileName::title('Договор.DOCX', 'DOCX'));
        self::assertSame('Договор.финал', DocumentFileName::title('Договор.финал', 'docx'));
    }

    public function testRejectsAnotherOfficeExtensionAndJunk(): void
    {
        self::assertNull(DocumentFileName::title('Договор.pdf', 'docx'));
        self::assertNull(DocumentFileName::title('Договор.pdf.docx', 'docx'));
        self::assertNull(DocumentFileName::title('.docx', 'docx'));
        self::assertNull(DocumentFileName::title('a/b.docx', 'docx'));
        self::assertNull(DocumentFileName::title("a\nb", 'docx'));
        self::assertNull(DocumentFileName::title('абв', 'docx', 2));
    }
}
