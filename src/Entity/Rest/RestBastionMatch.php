<?php

declare(strict_types=1);

namespace App\Entity\Rest;

use App\Entity\User\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'rest_bastion_match')]
#[ORM\Index(name: 'rest_bastion_match_queue_idx', columns: ['mode', 'status', 'updated_at'])]
#[ORM\Index(name: 'rest_bastion_match_host_idx', columns: ['host_id', 'updated_at'])]
final class RestBastionMatch
{
    #[ORM\Id]
    #[ORM\Column(length: 8)]
    private string $code;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'host_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $host;

    #[ORM\Column(length: 16)]
    private string $mode;

    #[ORM\Column(length: 16)]
    private string $topology;

    #[ORM\Column(length: 16)]
    private string $arrangement;

    #[ORM\Column(name: 'biome_id', length: 32)]
    private string $biomeId;

    #[ORM\Column(name: 'campaign_level', type: Types::SMALLINT, nullable: true)]
    private ?int $campaignLevel = null;

    #[ORM\Column(length: 16)]
    private string $status;

    #[ORM\Column(type: Types::BIGINT)]
    private string $seed;

    #[ORM\Column(type: 'jsonb')]
    private array $slots;

    #[ORM\Column(type: 'jsonb')]
    private array $state;

    #[ORM\Column]
    private int $version;

    #[ORM\Column(name: 'updated_at', columnDefinition: 'TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL')]
    private \DateTimeImmutable $updatedAt;
}
