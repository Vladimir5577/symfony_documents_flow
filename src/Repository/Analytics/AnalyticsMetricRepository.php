<?php

namespace App\Repository\Analytics;

use App\Entity\Analytics\AnalyticsMetric;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AnalyticsMetric>
 */
class AnalyticsMetricRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnalyticsMetric::class);
    }

    /**
     * @return string[]
     */
    public function findDistinctTypes(): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.type')
            ->orderBy('m.type', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_column($rows, 'type');
    }
}
