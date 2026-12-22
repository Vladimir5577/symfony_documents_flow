<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsCategory;
use App\Repository\Analytics\AnalyticsBoardRepository;
use App\Repository\Analytics\AnalyticsPeriodRepository;
use App\Repository\Analytics\AnalyticsReportRepository;
use App\Repository\User\UserRepository;
use App\Service\Analytics\ApproveReportService;
use App\Service\Analytics\FillReportValueService;
use App\Service\ApiExternal\ContractApplication\ContractApplicationApiService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/admin/clients-department-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminClientsDepartmentReportController extends AbstractAdminWeeklyReportController
{
    private const API_PAGE_LIMIT = 100;
    private const MAX_PAGES = 500;
    private const ROOT_METRIC_KEY = 'clients_department_contract_applications_apply_count';

    /** @var array<string, string> Нормализованное значение organization => analytics_metrics.business_key */
    private const ORGANIZATION_METRIC_MAP = [
        'ГУП ДНР "ДОНСНАБКОМПЛЕКТ"' => 'clients_department_contract_applications_apply_count_head_office',
        'ДОНЕЦКИЙ ФИЛИАЛ'           => 'clients_department_contract_applications_apply_count_donetsk',
        'МАКЕЕВСКИЙ ФИЛИАЛ'         => 'clients_department_contract_applications_apply_count_makeevka',
        'МАРИУПОЛЬСКИЙ ФИЛИАЛ'      => 'clients_department_contract_applications_apply_count_mariupol',
        'ШАХТЕРСКИЙ ФИЛИАЛ'         => 'clients_department_contract_applications_apply_count_shakhtersk',
        'ГОРЛОВСКИЙ ФИЛИАЛ'         => 'clients_department_contract_applications_apply_count_gorlovka',
        'ЕНАКИЕВСКИЙ ФИЛИАЛ'        => 'clients_department_contract_applications_apply_count_enakievo',
    ];

    /** @var array<string, string> */
    private const BRANCH_FALLBACK_LABELS = [
        'clients_department_contract_applications_apply_count_head_office' => 'Головная',
        'clients_department_contract_applications_apply_count_donetsk'     => 'Донецк',
        'clients_department_contract_applications_apply_count_makeevka'    => 'Макеевка',
        'clients_department_contract_applications_apply_count_mariupol'    => 'Мариуполь',
        'clients_department_contract_applications_apply_count_shakhtersk'  => 'Шахтёрск',
        'clients_department_contract_applications_apply_count_gorlovka'    => 'Горловка',
        'clients_department_contract_applications_apply_count_enakievo'    => 'Енакиево',
    ];

    public function __construct(
        EntityManagerInterface $em,
        AnalyticsBoardRepository $boardRepository,
        AnalyticsPeriodRepository $periodRepository,
        AnalyticsReportRepository $reportRepository,
        UserRepository $userRepository,
        FillReportValueService $fillService,
        ApproveReportService $approveService,
        private readonly ContractApplicationApiService $contractApplicationApi,
    ) {
        parent::__construct($em, $boardRepository, $periodRepository, $reportRepository, $userRepository, $fillService, $approveService);
    }

    #[Route('/preview', name: 'spa_api_analytics_admin_clients_department_reports_preview', methods: ['POST'])]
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

        $boardContext = $this->resolveWeeklyBoardContext(AnalyticsCategory::ClientsDepartment, [self::ROOT_METRIC_KEY]);
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap] = $boardContext;
        ['dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'weeks' => $weeks, 'tz' => $tz] = $range;

        $aggregated = $this->fetchAndAggregateByWeek($weeks, $tz);
        if ($aggregated instanceof JsonResponse) {
            return $aggregated;
        }

        ['counts' => $countsByWeek, 'unknown' => $unknownOrganizations] = $aggregated;

        $mondayDates = array_map(
            static fn (\DateTimeImmutable $monday): \DateTimeImmutable => new \DateTimeImmutable($monday->format('Y-m-d')),
            $weeks,
        );
        $existingReportsByMonday = $this->findExistingReportsByStartDate($board, $mondayDates);

        $branches = [];
        foreach (self::BRANCH_FALLBACK_LABELS as $metricKey => $fallbackLabel) {
            $branches[] = [
                'metricKey' => $metricKey,
                'label' => isset($metricMap[$metricKey])
                    ? ($metricMap[$metricKey]->getMetric()?->getName() ?: $fallbackLabel)
                    : $fallbackLabel,
            ];
        }

        $warnings = [];
        $missingChildKeys = array_values(array_diff(
            array_values(self::ORGANIZATION_METRIC_MAP),
            array_keys($metricMap),
        ));
        if ($missingChildKeys !== []) {
            $warnings[] = sprintf(
                'В активной версии доски (v%d) отсутствуют дочерние метрики: %s. Они будут пропущены при сохранении.',
                $activeVersion->getVersionNumber(),
                implode(', ', $missingChildKeys),
            );
        }
        foreach ($unknownOrganizations as $org => $ids) {
            $warnings[] = sprintf(
                'Неизвестная организация «%s» (заявки: %s) — учтены в «Всего», но не попали в филиалы.',
                $org,
                $this->formatWarningIds($ids),
            );
        }

        $weeksPayload = [];
        foreach ($weeks as $monday) {
            $periodCandidate = AnalyticsPeriod::forIsoWeek((int) $monday->format('o'), (int) $monday->format('W'));
            $mondayKey = $periodCandidate->getStartDate()->format('Y-m-d');
            $weekCounts = $countsByWeek[$mondayKey];

            $byBranch = [];
            foreach (array_keys(self::BRANCH_FALLBACK_LABELS) as $metricKey) {
                $byBranch[$metricKey] = $weekCounts[$metricKey] ?? 0;
            }

            $weeksPayload[] = [
                'period' => [
                    'startDate' => $mondayKey,
                    'endDate' => $periodCandidate->getEndDate()->format('Y-m-d'),
                    'humanLabel' => $periodCandidate->getHumanLabel(),
                    'displayLabel' => $periodCandidate->getDisplayLabel(),
                ],
                'total' => $weekCounts[self::ROOT_METRIC_KEY] ?? 0,
                'byBranch' => $byBranch,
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

    #[Route('/generate', name: 'spa_api_analytics_admin_clients_department_reports_generate', methods: ['POST'])]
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

        $boardContext = $this->resolveWeeklyBoardContext(AnalyticsCategory::ClientsDepartment, [self::ROOT_METRIC_KEY]);
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap] = $boardContext;
        ['weeks' => $weeks, 'tz' => $tz] = $range;

        $author = $this->resolveFirstAdmin();
        if (!$author instanceof User) {
            return $this->json(
                ['error' => 'Не найден ни один пользователь с ролью ROLE_ADMIN для поля created_by.'],
                Response::HTTP_CONFLICT,
            );
        }

        $aggregated = $this->fetchAndAggregateByWeek($weeks, $tz);
        if ($aggregated instanceof JsonResponse) {
            return $aggregated;
        }

        ['counts' => $countsByWeek] = $aggregated;
        $confirm = (bool) ($payload['confirm'] ?? false);

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $metricMap,
                $weeks,
                $countsByWeek,
                $author,
                $currentUser,
                $confirm,
            ): array {
                $createdCount = 0;
                $overwrittenCount = 0;
                $reports = [];

                foreach ($weeks as $monday) {
                    $weekKey = $monday->format('Y-m-d');
                    $values = [];
                    foreach ($countsByWeek[$weekKey] as $businessKey => $count) {
                        $vm = $metricMap[$businessKey] ?? null;
                        if ($vm !== null && $vm->getId() !== null) {
                            $values[$vm->getId()] = (string) $count;
                        }
                    }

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
     * Потоково загружает страницы заявок из don_snab (с запасом ±1 день на границы таймзон)
     * и сразу агрегирует в счётчики по неделям.
     *
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     counts: array<string, array<string, int>>,
     *     unknown: array<string, list<int>>
     * }|JsonResponse
     */
    private function fetchAndAggregateByWeek(array $weeks, \DateTimeZone $tz): array|JsonResponse
    {
        @set_time_limit(120);

        $emptyTemplate = [self::ROOT_METRIC_KEY => 0];
        foreach (self::ORGANIZATION_METRIC_MAP as $metricKey) {
            $emptyTemplate[$metricKey] = 0;
        }

        $counts = [];
        foreach ($weeks as $monday) {
            $counts[$monday->format('Y-m-d')] = $emptyTemplate;
        }

        $firstMonday = $weeks[0];
        $lastSunday = $weeks[array_key_last($weeks)]->modify('+6 days');
        $fetchFrom = $firstMonday->modify('-1 day')->format('Y-m-d');
        $fetchTo = $lastSunday->modify('+1 day')->format('Y-m-d');

        /** @var array<int, true> $seenIds */
        $seenIds = [];
        $unknown = [];
        $page = 1;

        try {
            do {
                if ($page > self::MAX_PAGES) {
                    return $this->json(
                        [
                            'error' => sprintf(
                                'Превышен лимит пагинации (%d страниц). Уменьшите диапазон дат.',
                                self::MAX_PAGES,
                            ),
                        ],
                        Response::HTTP_BAD_GATEWAY,
                    );
                }

                $list = $this->contractApplicationApi->getList([
                    'page' => $page,
                    'limit' => self::API_PAGE_LIMIT,
                    'dateFrom' => $fetchFrom,
                    'dateTo' => $fetchTo,
                    'sort' => 'id',
                    'order' => 'asc',
                ]);

                if ($list->items === []) {
                    break;
                }

                foreach ($list->items as $app) {
                    if (isset($seenIds[$app->id])) {
                        continue;
                    }
                    $seenIds[$app->id] = true;

                    $createdLocal = $app->createdAt->setTimezone($tz);
                    $weekKey = $this->isoWeekMonday($createdLocal, $tz)->format('Y-m-d');
                    if (!isset($counts[$weekKey])) {
                        continue;
                    }

                    ++$counts[$weekKey][self::ROOT_METRIC_KEY];

                    $normalizedOrg = $this->normalizeOrganization($app->organization);
                    $childKey = self::ORGANIZATION_METRIC_MAP[$normalizedOrg] ?? null;
                    if ($childKey !== null) {
                        ++$counts[$weekKey][$childKey];
                    } else {
                        $label = $app->organization !== null && trim($app->organization) !== ''
                            ? trim($app->organization)
                            : '<пусто>';
                        $unknown[$label][] = $app->id;
                    }
                }

                $totalPages = max(1, $list->pages);
                ++$page;
            } while ($page <= $totalPages);
        } catch (\Throwable $e) {
            return $this->json(
                ['error' => 'Ошибка загрузки заявок из don_snab: ' . $e->getMessage()],
                Response::HTTP_BAD_GATEWAY,
            );
        }

        return ['counts' => $counts, 'unknown' => $unknown];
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
