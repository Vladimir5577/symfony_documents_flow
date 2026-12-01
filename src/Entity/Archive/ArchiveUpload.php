<?php

declare(strict_types=1);

namespace App\Entity\Archive;

use App\Entity\User\User;
use App\Repository\Archive\ArchiveUploadRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * Загрузка файла в архив. Paperless видит только служебного пользователя группы,
 * настоящего автора помним здесь.
 *
 * Paperless обрабатывает файл асинхронно (OCR): сначала есть только task_id,
 * document_id появляется, когда задача прошла. failed_at/error — задача упала.
 */
#[ORM\Entity(repositoryClass: ArchiveUploadRepository::class)]
#[ORM\Table(name: 'archive_upload')]
#[ORM\UniqueConstraint(name: 'uniq_archive_upload_task', columns: ['task_id'])]
#[ORM\Index(name: 'idx_archive_upload_document', columns: ['group_id', 'document_id'])]
class ArchiveUpload
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ArchiveGroup::class)]
    #[ORM\JoinColumn(name: 'group_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ArchiveGroup $group;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(name: 'task_id', length: 64)]
    private string $taskId;

    #[ORM\Column(name: 'original_name', length: 255)]
    private string $originalName = '';

    #[ORM\Column(name: 'document_id', nullable: true)]
    private ?int $documentId = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(name: 'failed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    #[Gedmo\Timestampable(on: 'create')]
    private ?\DateTimeImmutable $createdAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGroup(): ArchiveGroup
    {
        return $this->group;
    }

    public function setGroup(ArchiveGroup $group): static
    {
        $this->group = $group;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getTaskId(): string
    {
        return $this->taskId;
    }

    public function setTaskId(string $taskId): static
    {
        $this->taskId = $taskId;

        return $this;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function setOriginalName(string $originalName): static
    {
        $this->originalName = $originalName;

        return $this;
    }

    public function getDocumentId(): ?int
    {
        return $this->documentId;
    }

    public function setDocumentId(?int $documentId): static
    {
        $this->documentId = $documentId;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }

    public function markFailed(string $error): static
    {
        $this->error = $error;
        $this->failedAt = new \DateTimeImmutable();

        return $this;
    }

    public function isPending(): bool
    {
        return $this->documentId === null && $this->failedAt === null;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }
}
