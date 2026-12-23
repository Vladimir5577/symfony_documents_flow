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
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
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
final class AnalyticsAdminBuhReportController extends AbstractAdminWeeklyReportController
{
    private const DEFAULT_EXTERNAL_API_URL = 'http://external_api_service:8087';
    private const FINANCE_SUMMARY_PATH = '/spa/api/external-api/buh/finance-summary';

    private const DEBIT_ROOT_METRIC_KEY = 'finance_debit';
    private const CREDIT_ROOT_METRIC_KEY = 'finance_credit';
    private const SALARY_ROOT_METRIC_KEY = 'finance_salary';
    private const TAXES_ROOT_METRIC_KEY = 'finance_taxes';
    private const INFLOW_ROOT_METRIC_KEY = 'finance_inflow';
    private const OUTFLOW_ROOT_METRIC_KEY = 'finance_outflow';

    private const SECTIONS = ['debit', 'credit', 'salary', 'taxes', 'inflow', 'outflow'];
    private const BRANCH_SLUGS = ['head_office', 'donetsk', 'mariupol', 'makeevka', 'shakhtersk', 'gorlovka', 'enakievo'];

    public function __construct(
        EntityManagerInterface $em,
        AnalyticsBoardRepository $boardRepository,
        AnalyticsPeriodRepository $periodRepository,
        AnalyticsReportRepository $reportRepository,
        UserRepository $userRepository,
        FillReportValueService $fillService,
        ApproveReportService $approveService,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%external_api_service_url%')]
        private readonly ?string $externalApiUrl = null,
    ) {
        parent::__construct($em, $boardRepository, $periodRepository, $reportRepository, $userRepository, $fillService, $approveService);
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
            'cashflowAccounts' => $summary['cashflowAccounts'] ?? [],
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
        $inflowRootVm = $metricMap[self::INFLOW_ROOT_METRIC_KEY];
        $outflowRootVm = $metricMap[self::OUTFLOW_ROOT_METRIC_KEY];
        $debitAccountCodes = array_column($summary['debitAccounts'] ?? [], 'code');
        $creditAccountCodes = array_column($summary['creditAccounts'] ?? [], 'code');
        $salaryAccountCodes = array_column($summary['salaryAccounts'] ?? [], 'code');
        $taxesAccountCodes = array_column($summary['taxesAccounts'] ?? [], 'code');
        $cashflowAccountCodes = array_column($summary['cashflowAccounts'] ?? [], 'code');

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $metricMap,
                $debitRootVm,
                $creditRootVm,
                $salaryRootVm,
                $taxesRootVm,
                $inflowRootVm,
                $outflowRootVm,
                $debitAccountCodes,
                $creditAccountCodes,
                $salaryAccountCodes,
                $taxesAccountCodes,
                $cashflowAccountCodes,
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
                    $turnoverPeriodText = sprintf('%s – %s', $week['startDate'], $week['endDate']);

                    $values = [];
                    foreach ([
                        [$debitRootVm, 'debit'],
                        [$creditRootVm, 'credit'],
                        [$salaryRootVm, 'salary'],
                        [$taxesRootVm, 'taxes'],
                        [$inflowRootVm, 'inflow'],
                        [$outflowRootVm, 'outflow'],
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
                            includeChildren: true,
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
                        $inflowRootVm->getId() => $this->buildNotesTree(
                            'Период оборота',
                            $turnoverPeriodText,
                            'turnover_dt',
                            $cashflowAccountCodes,
                            $week['inflow']['accountTotals'] ?? [],
                        ),
                        $outflowRootVm->getId() => $this->buildNotesTree(
                            'Период оборота',
                            $turnoverPeriodText,
                            'turnover_kt',
                            $cashflowAccountCodes,
                            $week['outflow']['accountTotals'] ?? [],
                        ),
                    ];

                    $saved = $this->upsertWeeklyReport(
                        $board,
                        $activeVersion,
                        $monday,
                        $values,
                        $notes,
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
                    'cashflowAccounts' => $payload['cashflowAccounts'] ?? null,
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
     *     board: \App\Entity\Analytics\AnalyticsBoard,
     *     version: \App\Entity\Analytics\AnalyticsBoardVersion,
     *     metricMap: array<string, \App\Entity\Analytics\AnalyticsBoardVersionMetric>
     * }|JsonResponse
     */
    private function resolveFinanceBoardContext(): array|JsonResponse
    {
        $requiredKeys = [
            self::DEBIT_ROOT_METRIC_KEY,
            self::CREDIT_ROOT_METRIC_KEY,
            self::SALARY_ROOT_METRIC_KEY,
            self::TAXES_ROOT_METRIC_KEY,
            self::INFLOW_ROOT_METRIC_KEY,
            self::OUTFLOW_ROOT_METRIC_KEY,
        ];
        foreach (self::SECTIONS as $section) {
            foreach (self::BRANCH_SLUGS as $slug) {
                $requiredKeys[] = sprintf('finance_%s_%s', $section, $slug);
            }
        }

        return $this->resolveWeeklyBoardContext(AnalyticsCategory::Finance, $requiredKeys);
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
        bool $includeChildren = false,
    ): array {
        return [
            ['key' => 'Источник', 'value' => '1С БУХ', 'children' => []],
            ['key' => $dateLabel, 'value' => $dateValue, 'children' => []],
            [
                'key' => sprintf('Счета (%s, %s)', $valueField, $includeChildren ? 'с субсчетами' : 'без субсчетов'),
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

    private function formatDecimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
