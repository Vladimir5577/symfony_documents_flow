<?php

declare(strict_types=1);

namespace App\Entity\Archive;

use App\Entity\User\User;
use App\Enum\Archive\ArchiveRole;
use App\Repository\Archive\ArchiveMemberRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

#[ORM\Entity(repositoryClass: ArchiveMemberRepository::class)]
#[ORM\Table(name: 'archive_member')]
#[ORM\UniqueConstraint(name: 'uniq_archive_member', columns: ['group_id', 'user_id'])]
class ArchiveMember
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ArchiveGroup::class)]
    #[ORM\JoinColumn(name: 'group_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ArchiveGroup $group;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 16, enumType: ArchiveRole::class)]
    private ArchiveRole $role = ArchiveRole::READER;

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

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getRole(): ArchiveRole
    {
        return $this->role;
    }

    public function setRole(ArchiveRole $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }
}
