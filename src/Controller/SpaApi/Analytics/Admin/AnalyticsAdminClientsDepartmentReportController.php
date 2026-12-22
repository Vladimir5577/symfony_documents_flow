<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Analytics\AnalyticsBoard;
use App\Entity\Analytics\AnalyticsBoardVersion;
use App\Entity\Analytics\AnalyticsBoardVersionMetric;
use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\Analytics\AnalyticsReport;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsCategory;
use App\Enum\Analytics\AnalyticsPeriodType;
use App\Enum\Analytics\AnalyticsReportStatus;
use App\Repository\Analytics\AnalyticsBoardRepository;
use App\Repository\Analytics\AnalyticsPeriodRepository;
use App\Repository\Analytics\AnalyticsReportRepository;
use App\Repository\User\UserRepository;
use App\Service\Analytics\ApproveReportService;
use App\Service\Analytics\FillReportValueService;
use App\Service\ApiExternal\ContractApplication\ContractApplicationApiService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/admin/clients-department-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminClientsDepartmentReportController extends AbstractController
{
    private const REPORT_TIMEZONE = 'Europe/Moscow';
    private const API_PAGE_LIMIT = 100;
    private const MAX_WEEKS = 52;
    private const MAX_PAGES = 500;
    private const MAX_WARNING_IDS = 20;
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
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsBoardRepository $boardRepository,
        private readonly AnalyticsPeriodRepository $periodRepository,
        private readonly AnalyticsReportRepository $reportRepository,
        private readonly UserRepository $userRepository,
        private readonly ContractApplicationApiService $contractApplicationApi,
        private readonly FillReportValueService $fillService,
        private readonly ApproveReportService $approveService,
    ) {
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

        $boardContext = $this->resolveBoardContext();
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap, 'missingChildKeys' => $missingChildKeys] = $boardContext;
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
        if ($missingChildKeys !== []) {
            $warnings[] = sprintf(
                'В активной версии доски (v%d) отсутствуют дочерние метрики: %s. Они будут пропущены при сохранении.',
                $activeVersion->getVersionNumber(),
                implode(', ', $missingChildKeys),
            );
        }
        foreach ($unknownOrganizations as $org => $ids) {
            $shownIds = \array_slice($ids, 0, self::MAX_WARNING_IDS);
            $restCount = \count($ids) - \count($shownIds);
            $idsText = '#' . implode(', #', $shownIds) . ($restCount > 0 ? sprintf(' и ещё %d', $restCount) : '');
            $warnings[] = sprintf(
                'Неизвестная организация «%s» (заявки: %s) — учтены в «Всего», но не попали в филиалы.',
                $org,
                $idsText,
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

        $boardContext = $this->resolveBoardContext();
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
                    $period = $this->getOrCreateWeeklyPeriod($monday);
                    $weekCounts = $countsByWeek[$weekKey];

                    $values = [];
                    foreach ($weekCounts as $businessKey => $count) {
                        $vm = $metricMap[$businessKey] ?? null;
                        if ($vm === null || $vm->getId() === null) {
                            continue;
                        }
                        $values[$vm->getId()] = (string) $count;
                    }

                    $existing = $this->reportRepository->findOneBy([
                        'board' => $board,
                        'period' => $period,
                    ]);

                    if ($existing instanceof AnalyticsReport) {
                        foreach ($existing->getValues()->toArray() as $oldValue) {
                            $this->em->remove($oldValue);
                            $existing->removeValue($oldValue);
                        }
                        $this->em->flush();

                        $existing->setBoardVersion($activeVersion);
                        $existing->setCreatedBy($author);
                        $existing->setStatus(AnalyticsReportStatus::Draft);
                        $existing->setApprovedBy(null);
                        $existing->setApprovedAt(null);
                        $existing->setComment(null);
                        $this->em->flush();

                        $report = $existing;
                        $overwritten = true;
                        ++$overwrittenCount;
                    } else {
                        $report = new AnalyticsReport();
                        $report->setBoardVersion($activeVersion);
                        $report->setPeriod($period);
                        $report->setCreatedBy($author);

                        $this->em->persist($report);
                        $this->em->flush();

                        $overwritten = false;
                        ++$createdCount;
                    }

                    $this->fillService->fillValues($report, $values, $author, forceEdit: true);

                    if ($confirm) {
                        $this->approveService->confirm($report, $currentUser);
                    }

                    $reports[] = [
                        'id' => $report->getId(),
                        'status' => $report->getStatus()?->value ?? AnalyticsReportStatus::Draft->value,
                        'overwritten' => $overwritten,
                        'periodLabel' => $period->getHumanLabel(),
                    ];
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
     * @return array<string, mixed>|JsonResponse
     */
    private function decodeJsonBody(Request $request): array|JsonResponse
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!\is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{
     *     dateFrom: string,
     *     dateTo: string,
     *     weeks: list<\DateTimeImmutable>,
     *     tz: \DateTimeZone
     * }|JsonResponse
     */
    private function resolveTargetWeeks(array $payload): array|JsonResponse
    {
        $tz = new \DateTimeZone(self::REPORT_TIMEZONE);
        $rawFrom = \is_string($payload['dateFrom'] ?? null) ? trim($payload['dateFrom']) : '';
        $rawTo = \is_string($payload['dateTo'] ?? null) ? trim($payload['dateTo']) : '';

        $fromDate = $this->parseDate($rawFrom, $tz);
        $toDate = $this->parseDate($rawTo, $tz);
        if (!$fromDate instanceof \DateTimeImmutable || !$toDate instanceof \DateTimeImmutable) {
            return $this->json(
                ['error' => 'Укажите корректные начальную и конечную даты в формате YYYY-MM-DD.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        if ($toDate < $fromDate) {
            return $this->json(
                ['error' => 'Конечная дата не может быть раньше начальной.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $currentMonday = $this->isoWeekMonday(new \DateTimeImmutable('now', $tz), $tz);
        $startMonday = $this->isoWeekMonday($fromDate, $tz);
        $endMonday = $this->isoWeekMonday($toDate, $tz);

        if ($endMonday > $currentMonday) {
            return $this->json(
                [
                    'error' => sprintf(
                        'Нельзя формировать отчёт за будущую неделю (%s > текущая %s).',
                        $endMonday->format('Y-m-d'),
                        $currentMonday->format('Y-m-d'),
                    ),
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $weeks = [];
        for ($cursor = $startMonday; $cursor <= $endMonday; $cursor = $cursor->modify('+7 days')) {
            $weeks[] = $cursor;
            if (\count($weeks) > self::MAX_WEEKS) {
                return $this->json(
                    ['error' => sprintf('Слишком большой диапазон (максимум %d недели за один запрос).', self::MAX_WEEKS)],
                    Response::HTTP_BAD_REQUEST,
                );
            }
        }

        return [
            'dateFrom' => $fromDate->format('Y-m-d'),
            'dateTo' => $toDate->format('Y-m-d'),
            'weeks' => $weeks,
            'tz' => $tz,
        ];
    }

    private function parseDate(string $raw, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($raw === '') {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);

        return ($dt !== false && $dt->format('Y-m-d') === $raw) ? $dt : null;
    }

    private function isoWeekMonday(\DateTimeImmutable $date, \DateTimeZone $tz): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', $tz))
            ->setISODate((int) $date->format('o'), (int) $date->format('W'))
            ->setTime(0, 0, 0);
    }

    /**
     * @return array{
     *     board: AnalyticsBoard,
     *     version: AnalyticsBoardVersion,
     *     metricMap: array<string, AnalyticsBoardVersionMetric>,
     *     missingChildKeys: list<string>
     * }|JsonResponse
     */
    private function resolveBoardContext(): array|JsonResponse
    {
        $board = $this->boardRepository->findOneBy(['category' => AnalyticsCategory::ClientsDepartment]);
        if (!$board instanceof AnalyticsBoard) {
            return $this->json(
                ['error' => 'Доска с категорией clients_department не найдена.'],
                Response::HTTP_CONFLICT,
            );
        }

        if ($board->getPeriodType() !== AnalyticsPeriodType::Weekly) {
            return $this->json(
                ['error' => sprintf('Доска «%s» должна иметь тип периода weekly.', $board->getName())],
                Response::HTTP_CONFLICT,
            );
        }

        $activeVersion = $board->getActiveVersion();
        if (!$activeVersion instanceof AnalyticsBoardVersion) {
            return $this->json(
                ['error' => sprintf('У доски «%s» нет активной версии.', $board->getName())],
                Response::HTTP_CONFLICT,
            );
        }

        $metricMap = [];
        foreach ($activeVersion->getVersionMetrics() as $vm) {
            $key = $vm->getMetric()?->getBusinessKey();
            if ($key !== null && $key !== '' && $vm->getId() !== null) {
                $metricMap[$key] = $vm;
            }
        }

        if (!isset($metricMap[self::ROOT_METRIC_KEY])) {
            return $this->json(
                [
                    'error' => sprintf(
                        'В активной версии доски (v%d) отсутствует корневая метрика %s.',
                        $activeVersion->getVersionNumber(),
                        self::ROOT_METRIC_KEY,
                    ),
                ],
                Response::HTTP_CONFLICT,
            );
        }

        $missingChildKeys = array_values(array_diff(
            array_values(self::ORGANIZATION_METRIC_MAP),
            array_keys($metricMap),
        ));

        return [
            'board' => $board,
            'version' => $activeVersion,
            'metricMap' => $metricMap,
            'missingChildKeys' => $missingChildKeys,
        ];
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

    /**
     * @param list<\DateTimeImmutable> $mondayDates
     *
     * @return array<string, array{id: int, status: string, statusLabel: string, periodLabel: string}>
     */
    private function findExistingReportsByStartDate(AnalyticsBoard $board, array $mondayDates): array
    {
        if ($mondayDates === []) {
            return [];
        }

        $periods = $this->periodRepository->findBy([
            'type' => AnalyticsPeriodType::Weekly,
            'startDate' => $mondayDates,
        ]);
        if ($periods === []) {
            return [];
        }

        $reports = $this->reportRepository->findBy([
            'board' => $board,
            'period' => $periods,
        ]);

        $map = [];
        foreach ($reports as $report) {
            $period = $report->getPeriod();
            if (!$period instanceof AnalyticsPeriod) {
                continue;
            }
            $status = $report->getStatus() ?? AnalyticsReportStatus::Draft;
            $key = $period->getStartDate()->format('Y-m-d');
            $map[$key] = [
                'id' => $report->getId(),
                'status' => $status->value,
                'statusLabel' => $status === AnalyticsReportStatus::Confirmed ? 'Подтверждён' : 'Черновик',
                'periodLabel' => $period->getHumanLabel(),
            ];
        }

        return $map;
    }

    private function getOrCreateWeeklyPeriod(\DateTimeImmutable $monday): AnalyticsPeriod
    {
        $periodDate = new \DateTimeImmutable($monday->format('Y-m-d'));
        $existing = $this->periodRepository->findOneBy([
            'type' => AnalyticsPeriodType::Weekly,
            'startDate' => $periodDate,
        ]);
        if ($existing instanceof AnalyticsPeriod) {
            return $existing;
        }

        $candidate = AnalyticsPeriod::forIsoWeek(
            (int) $monday->format('o'),
            (int) $monday->format('W'),
        );

        $this->em->getConnection()->executeStatement(
            'INSERT INTO analytics_periods (type, start_date, end_date) VALUES (:type, :startDate, :endDate) ON CONFLICT (type, start_date) DO NOTHING',
            [
                'type' => $candidate->getType()->value,
                'startDate' => $candidate->getStartDate()->format('Y-m-d'),
                'endDate' => $candidate->getEndDate()->format('Y-m-d'),
            ],
        );

        $period = $this->periodRepository->findOneBy([
            'type' => AnalyticsPeriodType::Weekly,
            'startDate' => $periodDate,
        ]);
        if (!$period instanceof AnalyticsPeriod) {
            throw new \RuntimeException(sprintf('Не удалось создать или найти период за неделю %s.', $monday->format('Y-m-d')));
        }

        return $period;
    }

    private function resolveFirstAdmin(): ?User
    {
        $admins = $this->userRepository->findByRoleName('ROLE_ADMIN');
        if ($admins === []) {
            return null;
        }

        usort($admins, static fn (User $a, User $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));

        return $admins[0];
    }
}
