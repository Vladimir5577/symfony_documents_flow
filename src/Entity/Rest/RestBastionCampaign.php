<?php

declare(strict_types=1);

namespace App\Entity\Rest;

use App\Entity\User\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'rest_bastion_campaign')]
final class RestBastionCampaign
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'completed_level', type: Types::SMALLINT, options: ['default' => 0])]
    private int $completedLevel = 0;

    #[ORM\Column(type: 'jsonb')]
    private array $stars = [];

    #[ORM\Column(name: 'updated_at', columnDefinition: 'TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL')]
    private \DateTimeImmutable $updatedAt;
}
