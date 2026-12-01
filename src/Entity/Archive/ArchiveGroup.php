<?php

declare(strict_types=1);

namespace App\Entity\Archive;

use App\Repository\Archive\ArchiveGroupRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * Группа архива — своё хранилище документов в Paperless.
 *
 * На каждую группу в Paperless заведены группа и служебный пользователь; все
 * запросы группы идут с его токеном, поэтому чужие документы Paperless не отдаст,
 * даже если в Symfony забыть проверку.
 */
#[ORM\Entity(repositoryClass: ArchiveGroupRepository::class)]
#[ORM\Table(name: 'archive_group')]
#[ORM\UniqueConstraint(name: 'uniq_archive_group_name', columns: ['name'])]
class ArchiveGroup
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(name: 'paperless_group_id')]
    private int $paperlessGroupId;

    #[ORM\Column(name: 'paperless_user_id')]
    private int $paperlessUserId;

    #[ORM\Column(name: 'paperless_token', length: 64)]
    private string $paperlessToken;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    #[Gedmo\Timestampable(on: 'create')]
    private ?\DateTimeImmutable $createdAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getPaperlessGroupId(): int
    {
        return $this->paperlessGroupId;
    }

    public function setPaperlessGroupId(int $paperlessGroupId): static
    {
        $this->paperlessGroupId = $paperlessGroupId;

        return $this;
    }

    public function getPaperlessUserId(): int
    {
        return $this->paperlessUserId;
    }

    public function setPaperlessUserId(int $paperlessUserId): static
    {
        $this->paperlessUserId = $paperlessUserId;

        return $this;
    }

    public function getPaperlessToken(): string
    {
        return $this->paperlessToken;
    }

    public function setPaperlessToken(string $paperlessToken): static
    {
        $this->paperlessToken = $paperlessToken;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }
}
