<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Repository\Analytics\AnalyticsReportValueRepository;

/**
 * Формирует облегчённый обзор раздела аналитики по корневым метрикам (1-й уровень):
 * текущее значение последней подтверждённой недели + среднее и тренд за месяц,
 * квартал (сезон: зима/весна/лето/осень) и год.
 */
final class AnalyticsOverviewService
{
    private const MONTH_WEEKS = 4;
    private const YEAR_WEEKS = 52;

    public function __construct(
        private readonly AnalyticsReportValueRepository $reportValueRepo,
    ) {
    }

    /**
     * @return array{
     *     actualDate: string|null,
     *     periods: array{
     *         month: array{startDate: string, endDate: string},
     *         quarter: array{startDate: string, endDate: string, season: string},
     *         year: array{startDate: string, endDate: string}
     *     }|null,
     *     metrics: list<array{
     *         metric_key: string,
     *         name: string,
     *         unit: string|null,
     *         currentValue: float|null,
     *         periods: array{
     *             month: array{average: float|null, trend: list<float>},
     *             quarter: array{average: float|null, trend: list<float>},
     *             year: array{average: float|null, trend: list<float>}
     *         }
     *     }>
     * }
     */
    public function buildOverview(string $category): array
    {
        $recentPeriods = $this->reportValueRepo->findRecentConfirmedPeriodsByCategory(
            $category,
            self::YEAR_WEEKS,
        );
        if ($recentPeriods === []) {
            return [
                'actualDate' => null,
                'periods'    => null,
                'metrics'    => [],
            ];
        }

        $latestPeriod = $recentPeriods[0];
        $oldestMonthPeriod = $recentPeriods[min(self::MONTH_WEEKS, count($recentPeriods)) - 1];
        $oldestYearPeriod = $recentPeriods[count($recentPeriods) - 1];

        $lastEndDate = new \DateTimeImmutable($latestPeriod['endDate']);
        $lastEndStr = $lastEndDate->format('Y-m-d');

        $monthStartStr = $oldestMonthPeriod['startDate'];
        $monthFromEndDateStr = $oldestMonthPeriod['endDate'];
        [$season, $quarterStartStr] = $this->resolveSeasonStart($lastEndDate);
        $yearStartStr = $oldestYearPeriod['startDate'];
        $yearFromEndDateStr = $oldestYearPeriod['endDate'];

        $fromEndDate = min($monthFromEndDateStr, $quarterStartStr, $yearFromEndDateStr);

        $rows = $this->reportValueRepo->findRootMetricValuesByEndDateRange(
            $category,
            $fromEndDate,
            $lastEndStr,
        );

        /** @var array<string, array{metric_key: string, name: string, unit: string|null, currentValue: float|null}> $latestMetrics */
        $latestMetrics = [];
        /** @var array<string, array<string, list<float>>> $trendsByMetric */
        $trendsByMetric = [];

        foreach ($rows as $row) {
            $metricKey = (string) $row['business_key'];
            $rowEndDate = (string) $row['end_date'];
            $value = $row['value_number'] !== null ? (float) $row['value_number'] : null;

            if ($rowEndDate === $lastEndStr) {
                $latestMetrics[$metricKey] = [
                    'metric_key'   => $metricKey,
                    'name'         => (string) $row['name'],
                    'unit'         => $row['unit'] !== null ? (string) $row['unit'] : null,
                    'currentValue' => $value,
                ];
            }

            if ($value === null) {
                continue;
            }

            if (!isset($trendsByMetric[$metricKey])) {
                $trendsByMetric[$metricKey] = [
                    'month'   => [],
                    'quarter' => [],
                    'year'    => [],
                ];
            }

            if ($rowEndDate >= $monthFromEndDateStr) {
                $trendsByMetric[$metricKey]['month'][] = $value;
            }
            if ($rowEndDate >= $quarterStartStr) {
                $trendsByMetric[$metricKey]['quarter'][] = $value;
            }
            if ($rowEndDate >= $yearFromEndDateStr) {
                $trendsByMetric[$metricKey]['year'][] = $value;
            }
        }

        $metrics = [];
        foreach ($latestMetrics as $metricKey => $meta) {
            $monthTrend = $trendsByMetric[$metricKey]['month'] ?? [];
            $quarterTrend = $trendsByMetric[$metricKey]['quarter'] ?? [];
            $yearTrend = $trendsByMetric[$metricKey]['year'] ?? [];

            $metrics[] = [
                'metric_key'   => $meta['metric_key'],
                'name'         => $meta['name'],
                'unit'         => $meta['unit'],
                'currentValue' => $meta['currentValue'],
                'periods'      => [
                    'month' => [
                        'average' => $this->computeAverage($monthTrend),
                        'trend'   => $monthTrend,
                    ],
                    'quarter' => [
                        'average' => $this->computeAverage($quarterTrend),
                        'trend'   => $quarterTrend,
                    ],
                    'year' => [
                        'average' => $this->computeAverage($yearTrend),
                        'trend'   => $yearTrend,
                    ],
                ],
            ];
        }

        return [
            'actualDate' => $lastEndStr,
            'periods'    => [
                'month'   => ['startDate' => $monthStartStr, 'endDate' => $lastEndStr],
                'quarter' => ['startDate' => $quarterStartStr, 'endDate' => $lastEndStr, 'season' => $season],
                'year'    => ['startDate' => $yearStartStr, 'endDate' => $lastEndStr],
            ],
            'metrics'    => $metrics,
        ];
    }

    /**
     * Квартал как метеорологический сезон:
     *   зима  — с 1 декабря (предыдущего года для января–февраля),
     *   весна — с 1 марта,
     *   лето  — с 1 июня,
     *   осень — с 1 сентября.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveSeasonStart(\DateTimeImmutable $date): array
    {
        $month = (int) $date->format('n');
        $year = (int) $date->format('Y');

        return match (true) {
            $month === 12 => ['winter', sprintf('%d-12-01', $year)],
            $month <= 2   => ['winter', sprintf('%d-12-01', $year - 1)],
            $month <= 5   => ['spring', sprintf('%d-03-01', $year)],
            $month <= 8   => ['summer', sprintf('%d-06-01', $year)],
            default       => ['autumn', sprintf('%d-09-01', $year)],
        };
    }

    /**
     * @param list<float> $values
     */
    private function computeAverage(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        return array_sum($values) / count($values);
    }
}
