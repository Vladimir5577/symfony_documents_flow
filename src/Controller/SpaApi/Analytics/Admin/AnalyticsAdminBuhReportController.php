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
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route('/spa/api/analytics/admin/buh-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminBuhReportController extends AbstractController
{
    private const DEFAULT_EXTERNAL_API_URL = 'http://external_api_service:8087';
    private const FINANCE_SUMMARY_PATH = '/spa/api/external-api/buh/finance-summary';

    private const DEBIT_ROOT_METRIC_KEY = 'finance_debit';
    private const CREDIT_ROOT_METRIC_KEY = 'finance_credit';
    private const SALARY_ROOT_METRIC_KEY = 'finance_salary';
    private const TAXES_ROOT_METRIC_KEY = 'finance_taxes';
    private const CASH_ROOT_METRIC_KEY = 'finance_cash';

    private const SECTIONS = ['debit', 'credit', 'salary', 'taxes', 'cash'];
    private const BRANCH_SLUGS = ['head_office', 'donetsk', 'mariupol', 'makeevka', 'shakhtersk', 'gorlovka', 'enakievo'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsBoardRepository $boardRepository,
        private readonly AnalyticsPeriodRepository $periodRepository,
        private readonly AnalyticsReportRepository $reportRepository,
        private readonly UserRepository $userRepository,
        private readonly FillReportValueService $fillService,
        private readonly ApproveReportService $approveService,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%external_api_service_url%')]
        private readonly ?string $externalApiUrl = null,
    ) {
    }

    #[Route('/preview', name: 'spa_api_analytics_admin_buh_reports_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $boardContext = $this->resolveFinanceBoardContext();
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'metricMap' => $metricMap] = $boardContext;

        $summary = $this->fetchFinanceSummary($payload, $request->headers->get('Authorization'));
        if ($summary instanceof JsonResponse) {
            return $summary;
        }

        $mondayDates = [];
        foreach ($summary['weeks'] as $week) {
            $mondayDates[] = new \DateTimeImmutable((string) $week['startDate']);
        }
        $existingReportsByMonday = $this->findExistingReportsByStartDate($board, $mondayDates);

        $branches = [];
        foreach ($summary['branches'] as $branch) {
            $slug = (string) ($branch['slug'] ?? '');
            $fallbackLabel = (string) ($branch['label'] ?? '');
            $debitKey = 'finance_debit_' . $slug;
            $branches[] = [
                'slug' => $slug,
                'label' => isset($metricMap[$debitKey])
                    ? ($metricMap[$debitKey]->getMetric()?->getName() ?: $fallbackLabel)
                    : $fallbackLabel,
            ];
        }

        $weeksPayload = [];
        foreach ($summary['weeks'] as $week) {
            $periodCandidate = AnalyticsPeriod::forIsoWeek((int) $week['isoYear'], (int) $week['isoWeek']);
            $mondayKey = $periodCandidate->getStartDate()->format('Y-m-d');

            $weekItem = [
                'period' => [
                    'startDate' => $mondayKey,
                    'endDate' => $periodCandidate->getEndDate()->format('Y-m-d'),
                    'humanLabel' => $periodCandidate->getHumanLabel(),
                    'displayLabel' => $periodCandidate->getDisplayLabel(),
                ],
                'snapshotDate' => (string) $week['snapshotDate'],
                'warnings' => \is_array($week['warnings'] ?? null) ? array_values($week['warnings']) : [],
                'existingReport' => $existingReportsByMonday[$mondayKey] ?? null,
            ];

            foreach (self::SECTIONS as $sectionKey) {
                $section = $week[$sectionKey];
                $rows = [];
                foreach ($section['rows'] as $row) {
                    $metricKey = (string) ($row['metricKey'] ?? '');
                    $fallbackLabel = (string) ($row['label'] ?? '');
                    $rows[] = [
                        'metricKey' => $metricKey,
                        'label' => isset($metricMap[$metricKey])
                            ? ($metricMap[$metricKey]->getMetric()?->getName() ?: $fallbackLabel)
                            : $fallbackLabel,
                        'byAccount' => $row['byAccount'] ?? [],
                        'total' => (float) ($row['total'] ?? 0),
                    ];
                }

                $weekItem[$sectionKey] = [
                    'rows' => $rows,
                    'accountTotals' => $section['accountTotals'] ?? [],
                    'grandTotal' => (float) ($section['grandTotal'] ?? 0),
                ];
            }

            $weeksPayload[] = $weekItem;
        }

        return $this->json([
            'dateFrom' => (string) $summary['dateFrom'],
            'dateTo' => (string) $summary['dateTo'],
            'debitAccounts' => $summary['debitAccounts'] ?? [],
            'creditAccounts' => $summary['creditAccounts'] ?? [],
            'salaryAccounts' => $summary['salaryAccounts'] ?? [],
            'taxesAccounts' => $summary['taxesAccounts'] ?? [],
            'cashAccounts' => $summary['cashAccounts'] ?? [],
            'branches' => $branches,
            'weeks' => $weeksPayload,
            'warnings' => \is_array($summary['warnings'] ?? null) ? array_values($summary['warnings']) : [],
        ]);
    }

    #[Route('/generate', name: 'spa_api_analytics_admin_buh_reports_generate', methods: ['POST'])]
    public function generate(Request $request, #[CurrentUser] ?User $currentUser): JsonResponse
    {
        if (!$currentUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $boardContext = $this->resolveFinanceBoardContext();
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap] = $boardContext;

        $author = $this->resolveFirstAdmin();
        if (!$author instanceof User) {
            return $this->json(
                ['error' => 'Не найден ни один пользователь с ролью ROLE_ADMIN для поля created_by.'],
                Response::HTTP_CONFLICT,
            );
        }

        $summary = $this->fetchFinanceSummary($payload, $request->headers->get('Authorization'));
        if ($summary instanceof JsonResponse) {
            return $summary;
        }

        foreach ($summary['weeks'] as $week) {
            foreach (self::SECTIONS as $sectionKey) {
                foreach ($week[$sectionKey]['rows'] ?? [] as $row) {
                    $metricKey = (string) ($row['metricKey'] ?? '');
                    if (!isset($metricMap[$metricKey])) {
                        return $this->json(
                            ['error' => sprintf('Шлюз API бухгалтерии вернул неизвестную метрику: %s.', $metricKey)],
                            Response::HTTP_BAD_GATEWAY,
                        );
                    }
                }
            }
        }

        $confirm = (bool) ($payload['confirm'] ?? false);
        $debitRootVm = $metricMap[self::DEBIT_ROOT_METRIC_KEY];
        $creditRootVm = $metricMap[self::CREDIT_ROOT_METRIC_KEY];
        $salaryRootVm = $metricMap[self::SALARY_ROOT_METRIC_KEY];
        $taxesRootVm = $metricMap[self::TAXES_ROOT_METRIC_KEY];
        $cashRootVm = $metricMap[self::CASH_ROOT_METRIC_KEY];
        $debitAccountCodes = array_column($summary['debitAccounts'] ?? [], 'code');
        $creditAccountCodes = array_column($summary['creditAccounts'] ?? [], 'code');
        $salaryAccountCodes = array_column($summary['salaryAccounts'] ?? [], 'code');
        $taxesAccountCodes = array_column($summary['taxesAccounts'] ?? [], 'code');
        $cashAccountCodes = array_column($summary['cashAccounts'] ?? [], 'code');

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $metricMap,
                $debitRootVm,
                $creditRootVm,
                $salaryRootVm,
                $taxesRootVm,
                $cashRootVm,
                $debitAccountCodes,
                $creditAccountCodes,
                $salaryAccountCodes,
                $taxesAccountCodes,
                $cashAccountCodes,
                $summary,
                $author,
                $currentUser,
                $confirm,
            ): array {
                $createdCount = 0;
                $overwrittenCount = 0;
                $reports = [];

                foreach ($summary['weeks'] as $week) {
                    $monday = new \DateTimeImmutable((string) $week['startDate']);
                    $period = $this->getOrCreateWeeklyPeriod($monday);
                    $turnoverPeriodText = sprintf('%s – %s', $week['startDate'], $week['endDate']);

                    $values = [];
                    foreach ([
                        [$debitRootVm, 'debit'],
                        [$creditRootVm, 'credit'],
                        [$salaryRootVm, 'salary'],
                        [$taxesRootVm, 'taxes'],
                        [$cashRootVm, 'cash'],
                    ] as [$rootVm, $sectionKey]) {
                        $values[$rootVm->getId()] = $this->formatDecimal((float) $week[$sectionKey]['grandTotal']);
                        foreach ($week[$sectionKey]['rows'] as $row) {
                            $values[$metricMap[$row['metricKey']]->getId()] = $this->formatDecimal((float) $row['total']);
                        }
                    }

                    $notes = [
                        $debitRootVm->getId() => $this->buildNotesTree(
                            'Дата среза',
                            (string) $week['snapshotDate'],
                            'closing_dt',
                            $debitAccountCodes,
                            $week['debit']['accountTotals'] ?? [],
                        ),
                        $creditRootVm->getId() => $this->buildNotesTree(
                            'Дата среза',
                            (string) $week['snapshotDate'],
                            'closing_kt',
                            $creditAccountCodes,
                            $week['credit']['accountTotals'] ?? [],
                        ),
                        $salaryRootVm->getId() => $this->buildNotesTree(
                            'Период оборота',
                            $turnoverPeriodText,
                            'turnover_kt',
                            $salaryAccountCodes,
                            $week['salary']['accountTotals'] ?? [],
                        ),
                        $taxesRootVm->getId() => $this->buildNotesTree(
                            'Период оборота',
                            $turnoverPeriodText,
                            'turnover_kt',
                            $taxesAccountCodes,
                            $week['taxes']['accountTotals'] ?? [],
                        ),
                        $cashRootVm->getId() => $this->buildNotesTree(
                            'Дата среза',
                            (string) $week['snapshotDate'],
                            'closing_dt',
                            $cashAccountCodes,
                            $week['cash']['accountTotals'] ?? [],
                        ),
                    ];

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

                    $this->fillService->fillValues($report, $values, $author, forceEdit: true, notes: $notes);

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
     * @return array<string, mixed>|JsonResponse
     */
    private function fetchFinanceSummary(array $payload, ?string $authorization): array|JsonResponse
    {
        @set_time_limit(120);

        $baseUrl = rtrim(trim((string) $this->externalApiUrl), '/');
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_EXTERNAL_API_URL;
        }

        $authHeader = trim((string) $authorization);
        if ($authHeader === '') {
            return $this->json(
                ['error' => 'Отсутствует заголовок Authorization для запроса к шлюзу external_api_service.'],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        try {
            $response = $this->httpClient->request('POST', $baseUrl . self::FINANCE_SUMMARY_PATH, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $authHeader,
                ],
                'json' => [
                    'dateFrom' => $payload['dateFrom'] ?? null,
                    'dateTo' => $payload['dateTo'] ?? null,
                    'debitAccounts' => $payload['debitAccounts'] ?? null,
                    'creditAccounts' => $payload['creditAccounts'] ?? null,
                    'salaryAccounts' => $payload['salaryAccounts'] ?? null,
                    'taxesAccounts' => $payload['taxesAccounts'] ?? null,
                    'cashAccounts' => $payload['cashAccounts'] ?? null,
                ],
                'timeout' => 120,
                'max_duration' => 120,
            ]);
            $statusCode = $response->getStatusCode();
            $rawContent = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            return $this->json(
                ['error' => 'Не удалось подключиться к шлюзу external_api_service: ' . $e->getMessage()],
                Response::HTTP_BAD_GATEWAY,
            );
        }

        $decoded = json_decode($rawContent, true);
        if ($statusCode < 200 || $statusCode >= 300) {
            $remoteError = \is_array($decoded) && isset($decoded['error']) && \is_string($decoded['error'])
                ? trim($decoded['error'])
                : '';
            $message = $remoteError !== ''
                ? $remoteError
                : sprintf('Шлюз API бухгалтерии вернул ошибку (код %d).', $statusCode);
            $outStatus = match ($statusCode) {
                400, 401, 403, 503 => $statusCode,
                default => Response::HTTP_BAD_GATEWAY,
            };

            return $this->json(['error' => $message], $outStatus);
        }

        if (!\is_array($decoded) || !\is_array($decoded['weeks'] ?? null) || !\is_array($decoded['branches'] ?? null)) {
            return $this->json(
                ['error' => 'Шлюз API бухгалтерии вернул некорректный ответ расчёта.'],
                Response::HTTP_BAD_GATEWAY,
            );
        }

        return $decoded;
    }

    /**
     * @return array{
     *     board: AnalyticsBoard,
     *     version: AnalyticsBoardVersion,
     *     metricMap: array<string, AnalyticsBoardVersionMetric>
     * }|JsonResponse
     */
    private function resolveFinanceBoardContext(): array|JsonResponse
    {
        $board = $this->boardRepository->findOneBy(['category' => AnalyticsCategory::Finance]);
        if (!$board instanceof AnalyticsBoard) {
            return $this->json(
                ['error' => 'Доска с категорией finance не найдена.'],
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

        $requiredKeys = [
            self::DEBIT_ROOT_METRIC_KEY,
            self::CREDIT_ROOT_METRIC_KEY,
            self::SALARY_ROOT_METRIC_KEY,
            self::TAXES_ROOT_METRIC_KEY,
            self::CASH_ROOT_METRIC_KEY,
        ];
        foreach (self::SECTIONS as $section) {
            foreach (self::BRANCH_SLUGS as $slug) {
                $requiredKeys[] = sprintf('finance_%s_%s', $section, $slug);
            }
        }

        $missing = array_values(array_filter(
            $requiredKeys,
            static fn (string $key): bool => !isset($metricMap[$key]),
        ));
        if ($missing !== []) {
            return $this->json(
                ['error' => 'В активной версии финансовой доски отсутствуют метрики: ' . implode(', ', $missing)],
                Response::HTTP_CONFLICT,
            );
        }

        return [
            'board' => $board,
            'version' => $activeVersion,
            'metricMap' => $metricMap,
        ];
    }

    /**
     * @param list<string>             $accountCodes
     * @param array<string, float|int> $accountTotals
     *
     * @return list<array{key: string, value: string, children: list<mixed>}>
     */
    private function buildNotesTree(
        string $dateLabel,
        string $dateValue,
        string $valueField,
        array $accountCodes,
        array $accountTotals,
    ): array {
        return [
            ['key' => 'Источник', 'value' => '1С БУХ', 'children' => []],
            ['key' => $dateLabel, 'value' => $dateValue, 'children' => []],
            [
                'key' => sprintf('Счета (%s, без субсчетов)', $valueField),
                'value' => implode(', ', $accountCodes),
                'children' => array_map(
                    static fn (string $code): array => [
                        'key' => $code,
                        'value' => number_format((float) ($accountTotals[$code] ?? 0.0), 2, ',', ' ') . ' руб.',
                        'children' => [],
                    ],
                    $accountCodes,
                ),
            ],
        ];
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

    private function formatDecimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
