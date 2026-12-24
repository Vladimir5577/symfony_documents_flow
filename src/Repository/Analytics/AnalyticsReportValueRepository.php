<?php

namespace App\Repository\Analytics;

use App\Entity\Analytics\AnalyticsReportValue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AnalyticsReportValue>
 */
class AnalyticsReportValueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnalyticsReportValue::class);
    }

    /**
     * Тянет полное дерево метрик из versions всех confirmed-отчётов
     * (вместе со значениями, если значение есть) — для построения иерархического
     * ответа SPA. Возвращает плоский список; группировка/дерево строится в сервисе.
     *
     * @return list<array{
     *     report_id:int,
     *     start_date:string,
     *     end_date:string,
     *     vm_id:int,
     *     parent_vm_id:int|null,
     *     position:int,
     *     business_key:string,
     *     name:string,
     *     unit:string|null,
     *     value_number:string|null,
     *     value_json:string|null
     * }>
     */
    public function findReportsWithMetricTree(
        string $category,
        ?string $from = null,
        ?string $to = null,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        $conn = $this->getEntityManager()->getConnection();

        // Подзапрос отбирает period_id с подтверждёнными отчётами доски данной категории
        // (LIMIT/OFFSET применяются к неделям, а не к строкам метрик).
        // Сортировка DESC — чтобы limit брал самые свежие недели.
        $subWhere = "b2.category = ?
                      AND r2.status = 'confirmed'";
        $subParams = [$category];

        if ($from !== null) {
            $subWhere .= ' AND p2.start_date >= ?';
            $subParams[] = $from;
        }
        if ($to !== null) {
            $subWhere .= ' AND p2.end_date <= ?';
            $subParams[] = $to;
        }

        $subLimit = '';
        if ($limit !== null) {
            $subLimit = ' LIMIT ? OFFSET ?';
            $subParams[] = $limit;
            $subParams[] = $offset;
        }

        $sql = <<<SQL
            SELECT
                r.id            AS report_id,
                p.start_date    AS start_date,
                p.end_date      AS end_date,
                bvm.id          AS vm_id,
                bvm.parent_id   AS parent_vm_id,
                bvm.position    AS position,
                m.business_key  AS business_key,
                m.name          AS name,
                m.unit          AS unit,
                rv.value_number AS value_number,
                rv.value_json   AS value_json
            FROM analytics_reports r
            JOIN analytics_periods p                   ON p.id = r.period_id
            JOIN analytics_board_version_metrics bvm   ON bvm.board_version_id = r.board_version_id
            JOIN analytics_metrics m                   ON m.id = bvm.metric_id
            LEFT JOIN analytics_report_values rv
                   ON rv.report_id = r.id
                  AND rv.board_version_metric_id = bvm.id
            WHERE m.category = ?
              AND r.status = 'confirmed'
              AND p.id IN (
                  SELECT p2.id
                  FROM analytics_reports r2
                  JOIN analytics_boards b2  ON b2.id = r2.board_id
                  JOIN analytics_periods p2 ON p2.id = r2.period_id
                  WHERE $subWhere
                  GROUP BY p2.id, p2.start_date
                  ORDER BY p2.start_date DESC$subLimit
              )
            ORDER BY p.start_date ASC, bvm.position ASC
        SQL;

        $params = array_merge([$category], $subParams);

        return $conn->executeQuery($sql, $params)->fetchAllAssociative();
    }

    /**
     * Последние N периодов (от свежего к более раннему) с подтверждёнными отчётами категории.
     *
     * @return list<array{startDate: string, endDate: string}>
     */
    public function findRecentConfirmedPeriodsByCategory(string $category, int $limit): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $safeLimit = max($limit, 1);

        $sql = <<<SQL
            SELECT DISTINCT
                p.start_date AS start_date,
                p.end_date   AS end_date
            FROM analytics_reports r
            JOIN analytics_boards b  ON b.id = r.board_id
            JOIN analytics_periods p ON p.id = r.period_id
            WHERE b.category = ?
              AND r.status = 'confirmed'
            ORDER BY p.end_date DESC
            LIMIT $safeLimit
        SQL;

        $rows = $conn->executeQuery($sql, [$category])->fetchAllAssociative();

        $periods = [];
        foreach ($rows as $row) {
            $periods[] = [
                'startDate' => (string) $row['start_date'],
                'endDate'   => (string) $row['end_date'],
            ];
        }

        return $periods;
    }

    /**
     * Значения только корневых метрик (parent_id IS NULL) подтверждённых отчётов
     * в диапазоне по end_date периода (включительно).
     *
     * @return list<array{
     *     start_date: string,
     *     end_date: string,
     *     position: int,
     *     business_key: string,
     *     name: string,
     *     unit: string|null,
     *     value_number: string|null
     * }>
     */
    public function findRootMetricValuesByEndDateRange(
        string $category,
        string $fromEndDate,
        string $toEndDate,
    ): array {
        $conn = $this->getEntityManager()->getConnection();

        $sql = <<<SQL
            SELECT
                p.start_date    AS start_date,
                p.end_date      AS end_date,
                bvm.position    AS position,
                m.business_key  AS business_key,
                m.name          AS name,
                m.unit          AS unit,
                rv.value_number AS value_number
            FROM analytics_reports r
            JOIN analytics_boards b                    ON b.id = r.board_id
            JOIN analytics_periods p                   ON p.id = r.period_id
            JOIN analytics_board_version_metrics bvm   ON bvm.board_version_id = r.board_version_id
            JOIN analytics_metrics m                   ON m.id = bvm.metric_id
            LEFT JOIN analytics_report_values rv
                   ON rv.report_id = r.id
                  AND rv.board_version_metric_id = bvm.id
            WHERE b.category = ?
              AND m.category = ?
              AND r.status = 'confirmed'
              AND bvm.parent_id IS NULL
              AND p.end_date >= ?
              AND p.end_date <= ?
            ORDER BY p.start_date ASC, bvm.position ASC
        SQL;

        return $conn->executeQuery($sql, [$category, $category, $fromEndDate, $toEndDate])->fetchAllAssociative();
    }
}
