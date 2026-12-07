<?php

declare(strict_types=1);

namespace App\Service\SpaApi\Documents;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Document\Document;
use App\Entity\Document\File;
use App\Repository\Document\DocumentFileSignatureRepository;
use App\Repository\Document\FileRepository;
use App\Service\Document\Convertor\DocxToPdfConvertorService;
use App\Service\Document\DocumentFileStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class DocumentAttachmentService
{
    private const MAX_FILE_SIZE = 10 * 1024 * 1024;

    public function __construct(
        private readonly FileRepository $fileRepository,
        private readonly DocumentFileSignatureRepository $signatures,
        private readonly DocumentApiPresenter $presenter,
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentFileStorage $storage,
        private readonly DocxToPdfConvertorService $docxToPdf,
    ) {
    }

    public function upload(Document $document, UploadedFile $uploaded, bool $ensureUniqueName = true): File
    {
        if ($uploaded->getSize() > self::MAX_FILE_SIZE) {
            throw new BadRequestHttpException(SpaApiError::POST_FILE_TOO_LARGE);
        }

        $clientName = $uploaded->getClientOriginalName();
        $fileEntity = new File();
        $fileEntity->setDocument($document);
        $this->storage->storeAttachment($fileEntity, $uploaded);

        $ext = strtolower(pathinfo((string) $fileEntity->getFilePath(), PATHINFO_EXTENSION));
        $base = pathinfo($clientName, PATHINFO_FILENAME);
        if ($base === '') {
            $base = 'file';
        }
        $displayName = $base . ($ext !== '' ? '.' . $ext : '');
        if ($ensureUniqueName) {
            $displayName = $this->uniqueDisplayName($document, $displayName);
        }
        $fileEntity->setTitle(pathinfo($displayName, PATHINFO_FILENAME));

        $document->addFile($fileEntity);
        $document->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->persist($fileEntity);
        $this->entityManager->flush();

        return $fileEntity;
    }

    /**
     * PDF-копия docx отдельным вложением: автор смотрит, не поехала ли вёрстка,
     * и подписывают уже её. Сам docx остаётся как был.
     */
    public function convertToPdf(Document $document, File $docx): File
    {
        if (strtolower(pathinfo((string) $docx->getFilePath(), PATHINFO_EXTENSION)) !== 'docx') {
            throw new BadRequestHttpException(SpaApiError::DOCUMENT_FILE_CONVERSION_FAILED);
        }

        $fs = new Filesystem();
        $dir = sys_get_temp_dir() . '/docx_to_pdf_' . bin2hex(random_bytes(8));
        $fs->mkdir($dir);

        try {
            $source = $dir . '/source.docx';
            if (!$this->storage->saveTo(DocumentFileStorage::attachmentKey($docx), $source)) {
                throw new BadRequestHttpException(SpaApiError::FILE_NOT_FOUND_ON_DISK);
            }

            $pdf = $this->docxToPdf->convert($source, $dir);
            $name = pathinfo($this->displayName($docx), PATHINFO_FILENAME) . '.pdf';

            return $this->upload($document, new UploadedFile($pdf, $name, 'application/pdf', null, true));
        } finally {
            $fs->remove($dir);
        }
    }

    public function rename(File $file, string $requested): File
    {
        $ext = DocumentFileName::officeExtension((string) $file->getFilePath());
        if ($ext === null) {
            throw new BadRequestHttpException(SpaApiError::DOCUMENT_FILE_NOT_DOCX);
        }

        $title = DocumentFileName::title($requested, $ext);
        if ($title === null) {
            throw new BadRequestHttpException(SpaApiError::DOCUMENT_FILE_NAME_INVALID);
        }

        $document = $file->getDocument();
        if ($document === null) {
            throw new BadRequestHttpException(SpaApiError::ATTACHMENT_NOT_FOUND);
        }

        $displayName = $this->uniqueDisplayName($document, $title . '.' . $ext, $file->getId());
        $file->setTitle(pathinfo($displayName, PATHINFO_FILENAME));
        $document->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        return $file;
    }

    /**
     * Проверка имени перед сохранением из редактора: занято ли имя и какое
     * свободное имя можно предложить.
     *
     * @return array{available: bool, suggested: string}
     */
    public function nameAvailability(Document $document, File $file, string $requested): array
    {
        $ext = DocumentFileName::officeExtension((string) $file->getFilePath());
        if ($ext === null) {
            return ['available' => true, 'suggested' => $this->displayName($file)];
        }

        $title = DocumentFileName::title($requested, $ext);
        if ($title === null) {
            return [
                'available' => false,
                'suggested' => $this->uniqueDisplayName($document, $this->displayName($file), $file->getId()),
            ];
        }

        $displayName = $title . '.' . $ext;
        $unique = $this->uniqueDisplayName($document, $displayName, $file->getId());

        return ['available' => $unique === $displayName, 'suggested' => $unique];
    }

    public function delete(Document $document, File $fileEntity): void
    {
        if ($fileEntity->getDocument()?->getId() !== $document->getId()) {
            throw new BadRequestHttpException(SpaApiError::ATTACHMENT_NOT_FOUND);
        }

        $document->removeFile($fileEntity);
        $document->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->remove($fileEntity);
        $this->entityManager->flush();
    }

    public function findForDocument(int $documentId, int $fileId): ?File
    {
        $fileEntity = $this->fileRepository->find($fileId);
        if ($fileEntity === null || $fileEntity->getDocument()?->getId() !== $documentId) {
            return null;
        }

        return $fileEntity;
    }

    /** То же имя, что в карточке: title и расширение из пути. */
    public function displayName(File $file): string
    {
        return (string) $this->presenter->presentDocumentFile($file)['filename'];
    }

    /**
     * Свободное имя с расширением: «имя (1).ext», «имя (2).ext».
     * Сравниваем базовые имена без расширения и без учёта регистра: файлы
     * «договор.docx» и «договор.xlsx» не должны существовать под одним именем.
     * Если у requested уже есть суффикс «(n)», ищем следующий номер,
     * а не делаем «(1) (1)».
     */
    private function uniqueDisplayName(Document $document, string $requested, ?int $exceptFileId = null): string
    {
        $requested = trim($requested);
        if ($requested === '') {
            $requested = 'file';
        }

        $ext = pathinfo($requested, PATHINFO_EXTENSION);
        $base = pathinfo($requested, PATHINFO_FILENAME);
        if ($base === '') {
            $base = $requested;
            $ext = '';
        }

        $taken = [];
        foreach ($document->getFiles() as $file) {
            if (!$file instanceof File) {
                continue;
            }
            if ($exceptFileId !== null && $file->getId() === $exceptFileId) {
                continue;
            }
            $name = $this->displayName($file);
            if ($name !== '') {
                $taken[mb_strtolower(pathinfo($name, PATHINFO_FILENAME))] = true;
            }
        }

        if (!isset($taken[mb_strtolower($base)])) {
            return $base . ($ext !== '' ? '.' . $ext : '');
        }

        $root = preg_replace('/\s+\(\d+\)$/u', '', $base);
        if (!is_string($root) || $root === '') {
            $root = $base;
        }

        for ($i = 1; ; $i++) {
            $suffix = sprintf(' (%d)', $i);
            $maxBase = max(1, 255 - mb_strlen($suffix) - ($ext !== '' ? mb_strlen($ext) + 1 : 0));
            $candidate = mb_substr($root, 0, $maxBase) . $suffix;
            if (!isset($taken[mb_strtolower($candidate)])) {
                return $candidate . ($ext !== '' ? '.' . $ext : '');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function presentFile(File $fileEntity): array
    {
        return $this->presenter->presentDocumentFile($fileEntity, $fileEntity->getSizeBytes(), $fileEntity->getContentType());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function presentFilesForDocument(Document $document): array
    {
        $files = [];
        foreach ($document->getFiles() as $file) {
            if ($file instanceof File) {
                $files[] = $file;
            }
        }

        $signers = $this->signatures->signerNamesByFile($files);
        $rows = [];
        foreach ($files as $file) {
            $row = $this->presentFile($file);
            $names = $signers[$file->getId()] ?? [];
            if ($names !== []) {
                $row['signers'] = $names;
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
