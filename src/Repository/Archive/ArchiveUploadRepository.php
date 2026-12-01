<?php

declare(strict_types=1);

namespace App\Repository\Archive;

use App\Entity\Archive\ArchiveGroup;
use App\Entity\Archive\ArchiveUpload;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArchiveUpload>
 */
class ArchiveUploadRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArchiveUpload::class);
    }

    /**
     * Ещё обрабатываются (все в группе) и упавшие за сутки (только свои) — то,
     * что показываем над списком документов.
     *
     * @return ArchiveUpload[]
     */
    public function findVisibleInProgress(ArchiveGroup $group, User $user): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.group = :group')
            ->andWhere('u.documentId IS NULL')
            ->andWhere('u.failedAt IS NULL OR (u.user = :user AND u.failedAt > :since)')
            ->setParameter('group', $group)
            ->setParameter('user', $user)
            ->setParameter('since', new \DateTimeImmutable('-1 day'))
            ->orderBy('u.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param int[] $documentIds
     *
     * @return array<int, ArchiveUpload> по document_id
     */
    public function findByDocumentIds(ArchiveGroup $group, array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('u')
            ->addSelect('usr')
            ->leftJoin('u.user', 'usr')
            ->where('u.group = :group')
            ->andWhere('u.documentId IN (:ids)')
            ->setParameter('group', $group)
            ->setParameter('ids', $documentIds)
            ->getQuery()
            ->getResult();

        $byDocument = [];
        foreach ($rows as $row) {
            $byDocument[$row->getDocumentId()] = $row;
        }

        return $byDocument;
    }
}
