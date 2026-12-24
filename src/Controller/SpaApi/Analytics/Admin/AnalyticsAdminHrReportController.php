<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsCategory;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/admin/hr-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminHrReportController extends AbstractAdminWeeklyReportController
{
    private const ROOT_STAFF_ACTUAL_KEY = 'hr_staff_actual_total';
    private const ROOT_HIRED_KEY = 'hr_hired_total';
    private const ROOT_FIRED_KEY = 'hr_fired_total';

    /** @var array<string, string> Нормализованное имя корневой организации => суффикс метрики */
    private const ORGANIZATION_SLUG_MAP = [
        'ГУП ДНР "ДОНСНАБКОМПЛЕКТ"'                                                                                   => 'head_office',
        'ДОНЕЦКИЙ ФИЛИАЛ'                                                                                             => 'donetsk',
        'МАРИУПОЛЬСКИЙ ФИЛИАЛ'                                                                                        => 'mariupol',
        'МАКЕЕВСКИЙ ФИЛИАЛ'                                                                                           => 'makeevka',
        'ШАХТЕРСКИЙ ФИЛИАЛ'                                                                                           => 'shakhtersk',
        'АМВРОСИЕВСКИЙ ФИЛИАЛ ГОСУДАРСТВЕННОГО УНИТАРНОГО ПРЕДПРИЯТИЯ ДОНЕЦКОЙ НАРОДНОЙ РЕСПУБЛИКИ "ДОНСНАБКОМПЛЕКТ"' => 'shakhtersk',
        'ГОРЛОВСКИЙ ФИЛИАЛ'                                                                                           => 'gorlovka',
        'ЕНАКИЕВСКИЙ ФИЛИАЛ'                                                                                          => 'enakievo',
    ];

    /** @var list<string> Сторонние организации, исключаемые из расчёта и предупреждений */
    private const EXCLUDED_ORGANIZATIONS = [
        'СТОРОННЯЯ',
        'МИНСТРОЙ',
    ];

    /** @var array<string, string> slug => человекочитаемый лейбл филиала */
    private const BRANCH_FALLBACK_LABELS = [
        'head_office' => 'Головная',
        'donetsk'     => 'Донецк',
        'mariupol'    => 'Мариуполь',
        'makeevka'    => 'Макеевка',
        'shakhtersk'  => 'Шахтёрск',
        'gorlovka'    => 'Горловка',
        'enakievo'    => 'Енакиево',
    ];

    #[Route('/preview', name: 'spa_api_analytics_admin_hr_reports_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $range = $this->resolveTargetWeeks($payload);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        $boardContext = $this->resolveWeeklyBoardContext(AnalyticsCategory::Hr, $this->requiredMetricKeys());
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'metricMap' => $metricMap] = $boardContext;
        ['dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'weeks' => $weeks] = $range;

        $aggregated = $this->aggregateFromUsers($weeks);
        $mondayDates = array_map(
            static fn (\DateTimeImmutable $monday): \DateTimeImmutable => new \DateTimeImmutable($monday->format('Y-m-d')),
            $weeks,
        );
        $existingReportsByMonday = $this->findExistingReportsByStartDate($board, $mondayDates);

        $branches = [];
        foreach (self::BRANCH_FALLBACK_LABELS as $slug => $fallbackLabel) {
            $metricName = $metricMap['hr_staff_actual_' . $slug]?->getMetric()?->getName();
            $label = $fallbackLabel;
            if (\is_string($metricName) && str_contains($metricName, '—')) {
                $parts = explode('—', $metricName, 2);
                $trimmed = trim($parts[1]);
                if ($trimmed !== '') {
                    $label = $trimmed;
                }
            }
            $branches[] = [
                'slug' => $slug,
                'label' => $label,
            ];
        }

        $warnings = [];
        foreach ($aggregated['unknownOrganizations'] as $orgName => $count) {
            $warnings[] = sprintf(
                'Организация «%s» не сопоставлена ни с одним из 7 филиалов (%d чел.) — не учтены в суммах.',
                $orgName,
                $count,
            );
        }

        $weeksPayload = [];
        foreach ($weeks as $monday) {
            $periodCandidate = AnalyticsPeriod::forIsoWeek((int) $monday->format('o'), (int) $monday->format('W'));
            $mondayKey = $periodCandidate->getStartDate()->format('Y-m-d');
            $weekData = $aggregated['weeks'][$mondayKey];

            $weeksPayload[] = [
                'period' => [
                    'startDate' => $mondayKey,
                    'endDate' => $periodCandidate->getEndDate()->format('Y-m-d'),
                    'humanLabel' => $periodCandidate->getHumanLabel(),
                    'displayLabel' => $periodCandidate->getDisplayLabel(),
                ],
                'staffActual' => $weekData['staffActual'],
                'hired' => $weekData['hired'],
                'fired' => $weekData['fired'],
                'existingReport' => $existingReportsByMonday[$mondayKey] ?? null,
            ];
        }

        return $this->json([
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'branches' => $branches,
            'weeks' => $weeksPayload,
            'warnings' => $warnings,
        ]);
    }

    #[Route('/generate', name: 'spa_api_analytics_admin_hr_reports_generate', methods: ['POST'])]
    public function generate(Request $request, #[CurrentUser] ?User $currentUser): JsonResponse
    {
        if (!$currentUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $range = $this->resolveTargetWeeks($payload);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        $boardContext = $this->resolveWeeklyBoardContext(AnalyticsCategory::Hr, $this->requiredMetricKeys());
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap] = $boardContext;
        ['weeks' => $weeks] = $range;

        $author = $this->resolveFirstAdmin();
        if (!$author instanceof User) {
            return $this->json(
                ['error' => 'Не найден ни один пользователь с ролью ROLE_ADMIN для поля created_by.'],
                Response::HTTP_CONFLICT,
            );
        }

        $aggregated = $this->aggregateFromUsers($weeks);
        $confirm = (bool) ($payload['confirm'] ?? false);

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $metricMap,
                $weeks,
                $aggregated,
                $author,
                $currentUser,
                $confirm,
            ): array {
                $createdCount = 0;
                $overwrittenCount = 0;
                $reports = [];

                foreach ($weeks as $monday) {
                    $weekKey = $monday->format('Y-m-d');
                    $weekData = $aggregated['weeks'][$weekKey];

                    $values = [];
                    $this->putSectionValues($values, $metricMap, 'hr_staff_actual', $weekData['staffActual']);
                    $this->putSectionValues($values, $metricMap, 'hr_hired', $weekData['hired']);
                    $this->putSectionValues($values, $metricMap, 'hr_fired', $weekData['fired']);

                    $saved = $this->upsertWeeklyReport(
                        $board,
                        $activeVersion,
                        $monday,
                        $values,
                        [],
                        $author,
                        $currentUser,
                        $confirm,
                    );
                    if ($saved['overwritten']) {
                        ++$overwrittenCount;
                    } else {
                        ++$createdCount;
                    }
                    $reports[] = $saved;
                }

                return [
                    'createdCount' => $createdCount,
                    'overwrittenCount' => $overwrittenCount,
                    'reports' => $reports,
                ];
            });
        } catch (UniqueConstraintViolationException) {
            return $this->json(
                ['error' => 'Один из отчётов за выбранный период был создан параллельно. Повторите запрос.'],
                Response::HTTP_CONFLICT,
            );
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(
            $result,
            $result['createdCount'] > 0 ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    /**
     * @return list<string>
     */
    private function requiredMetricKeys(): array
    {
        $keys = [
            self::ROOT_STAFF_ACTUAL_KEY,
            self::ROOT_HIRED_KEY,
            self::ROOT_FIRED_KEY,
        ];
        foreach (array_keys(self::BRANCH_FALLBACK_LABELS) as $slug) {
            $keys[] = 'hr_staff_actual_' . $slug;
            $keys[] = 'hr_hired_' . $slug;
            $keys[] = 'hr_fired_' . $slug;
        }

        return $keys;
    }

    /**
     * @param array<int, string>                                          $values
     * @param array<string, \App\Entity\Analytics\AnalyticsBoardVersionMetric> $metricMap
     * @param array{total: int, byBranch: array<string, int>}             $section
     */
    private function putSectionValues(array &$values, array $metricMap, string $prefix, array $section): void
    {
        $rootVm = $metricMap[$prefix . '_total'] ?? null;
        if ($rootVm !== null && $rootVm->getId() !== null) {
            $values[$rootVm->getId()] = (string) $section['total'];
        }
        foreach ($section['byBranch'] as $slug => $count) {
            $vm = $metricMap[$prefix . '_' . $slug] ?? null;
            if ($vm !== null && $vm->getId() !== null) {
                $values[$vm->getId()] = (string) $count;
            }
        }
    }

    /**
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     weeks: array<string, array{
     *         staffActual: array{total: int, byBranch: array<string, int>},
     *         hired: array{total: int, byBranch: array<string, int>},
     *         fired: array{total: int, byBranch: array<string, int>}
     *     }>,
     *     unknownOrganizations: array<string, int>
     * }
     */
    private function aggregateFromUsers(array $weeks): array
    {
        $sql = <<<'SQL'
            WITH RECURSIVE org_tree AS (
                SELECT id, short_name, parent_id, id AS root_id, short_name AS root_name
                FROM organization
                WHERE parent_id IS NULL
                UNION ALL
                SELECT o.id, o.short_name, o.parent_id, t.root_id, t.root_name
                FROM organization o
                JOIN org_tree t ON o.parent_id = t.id
            )
            SELECT
                u.hired_at,
                u.dismissal_date,
                t.root_name
            FROM "user" u
            LEFT JOIN org_tree t ON t.id = u.organization_id
            WHERE u.deleted_at IS NULL
        SQL;

        /** @var list<array{hired_at: ?string, dismissal_date: ?string, root_name: ?string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative($sql);

        $emptyByBranch = array_fill_keys(array_keys(self::BRANCH_FALLBACK_LABELS), 0);
        $weekRanges = [];
        $resultWeeks = [];
        foreach ($weeks as $monday) {
            $mondayKey = $monday->format('Y-m-d');
            $sundayKey = $monday->modify('+6 days')->format('Y-m-d');
            $weekRanges[$mondayKey] = [$mondayKey, $sundayKey];
            $resultWeeks[$mondayKey] = [
                'staffActual' => ['total' => 0, 'byBranch' => $emptyByBranch],
                'hired' => ['total' => 0, 'byBranch' => $emptyByBranch],
                'fired' => ['total' => 0, 'byBranch' => $emptyByBranch],
            ];
        }

        /** @var array<string, int> $unknownOrganizations */
        $unknownOrganizations = [];

        foreach ($rows as $row) {
            $rawRoot = $row['root_name'];
            $normalizedRoot = $this->normalizeOrganization($rawRoot);

            if ($normalizedRoot === '' || \in_array($normalizedRoot, self::EXCLUDED_ORGANIZATIONS, true)) {
                continue;
            }

            $hiredAt = $row['hired_at'];
            $dismissalDate = $row['dismissal_date'];
            if ($hiredAt === null || $hiredAt === '') {
                continue;
            }

            $hasDismissalDate = $dismissalDate !== null && $dismissalDate !== '';

            $slug = self::ORGANIZATION_SLUG_MAP[$normalizedRoot] ?? null;
            if ($slug === null) {
                $unknownOrganizations[trim((string) $rawRoot)] = ($unknownOrganizations[trim((string) $rawRoot)] ?? 0) + 1;
                continue;
            }

            foreach ($weekRanges as $mondayKey => [$start, $end]) {
                if ($hiredAt <= $end && (!$hasDismissalDate || $dismissalDate > $end)) {
                    ++$resultWeeks[$mondayKey]['staffActual']['total'];
                    ++$resultWeeks[$mondayKey]['staffActual']['byBranch'][$slug];
                }
                if ($hiredAt >= $start && $hiredAt <= $end) {
                    ++$resultWeeks[$mondayKey]['hired']['total'];
                    ++$resultWeeks[$mondayKey]['hired']['byBranch'][$slug];
                }
                if ($hasDismissalDate && $dismissalDate >= $start && $dismissalDate <= $end) {
                    ++$resultWeeks[$mondayKey]['fired']['total'];
                    ++$resultWeeks[$mondayKey]['fired']['byBranch'][$slug];
                }
            }
        }

        arsort($unknownOrganizations);

        return [
            'weeks' => $resultWeeks,
            'unknownOrganizations' => $unknownOrganizations,
        ];
    }

    private function normalizeOrganization(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $normalized = mb_strtoupper(trim($raw), 'UTF-8');
        $normalized = str_replace(['«', '»', 'Ё'], ['"', '"', 'Е'], $normalized);

        return (string) preg_replace('/\s+/u', ' ', $normalized);
    }
}
