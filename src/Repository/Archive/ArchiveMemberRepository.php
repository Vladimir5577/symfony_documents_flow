<?php

declare(strict_types=1);

namespace App\Repository\Archive;

use App\Entity\Archive\ArchiveGroup;
use App\Entity\Archive\ArchiveMember;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArchiveMember>
 */
class ArchiveMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArchiveMember::class);
    }

    public function findOneByGroupAndUser(ArchiveGroup $group, User $user): ?ArchiveMember
    {
        return $this->findOneBy(['group' => $group, 'user' => $user]);
    }

    /**
     * @return ArchiveMember[]
     */
    public function findByUser(User $user): array
    {
        return $this->createQueryBuilder('m')
            ->addSelect('g')
            ->join('m.group', 'g')
            ->where('m.user = :user')
            ->setParameter('user', $user)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return ArchiveMember[]
     */
    public function findByGroup(ArchiveGroup $group): array
    {
        return $this->createQueryBuilder('m')
            ->addSelect('u')
            ->join('m.user', 'u')
            ->where('m.group = :group')
            ->setParameter('group', $group)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
