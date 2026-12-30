<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Repository\Analytics\AnalyticsReportRepository;
use App\Repository\Analytics\AnalyticsReportValueRepository;

final class WeeklyReportTreeService
{
    public function __construct(
        private readonly AnalyticsReportValueRepository $reportValueRepo,
        private readonly AnalyticsReportRepository $reportRepo,
    ) {
    }

    public function buildWeeks(
        string $category,
        ?string $from = null,
        ?string $to = null,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        $availableWeeks = $this->reportRepo->findAvailableWeeksByCategory(
            $category,
            $from,
            $to,
        );

        $rows = $this->reportValueRepo->findReportsWithMetricTree(
            $category,
            $from,
            $to,
            $limit,
            $offset,
        );
        if ($rows === []) {
            return ['availableWeeks' => $availableWeeks, 'weeks' => []];
        }

        $grouped = [];
        foreach ($rows as $row) {
            $key = $row['start_date'];
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'startDate' => $row['start_date'],
                    'endDate'   => $row['end_date'],
                    'rows'      => [],
                ];
            }
            $grouped[$key]['rows'][] = $row;
        }

        $weeks = [];
        foreach ($grouped as $period) {
            $weeks[] = [
                'startDate' => $period['startDate'],
                'endDate'   => $period['endDate'],
                'reports'   => $this->buildTree($period['rows']),
            ];
        }

        return ['availableWeeks' => $availableWeeks, 'weeks' => $weeks];
    }

    private function buildTree(array $rows): array
    {
        $nodes = [];
        $childrenByParent = [];

        foreach ($rows as $row) {
            $vmId = (int) $row['vm_id'];

            $valueJson = $row['value_json'];
            if (is_string($valueJson) && $valueJson !== '') {
                $valueJson = json_decode($valueJson, true);
            }

            $nodes[$vmId] = [
                'metric_key'  => $row['business_key'],
                'name'        => $row['name'],
                'unit'        => $row['unit'],
                'valueNumber' => $row['value_number'] !== null ? (float) $row['value_number'] : null,
                'valueJSON'   => $valueJson ?: null,
            ];

            $parentKey = $row['parent_vm_id'] !== null ? (int) $row['parent_vm_id'] : 0;
            $childrenByParent[$parentKey][] = $vmId;
        }

        $build = function (int $parentKey) use (&$build, &$nodes, &$childrenByParent): array {
            $result = [];
            foreach ($childrenByParent[$parentKey] ?? [] as $vmId) {
                $node = $nodes[$vmId];
                $node['children'] = $build($vmId);
                $result[] = $node;
            }
            return $result;
        };

        return $build(0);
    }
}
