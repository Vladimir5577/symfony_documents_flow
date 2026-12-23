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

#[Route('/spa/api/analytics/admin/mechanics-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminMechanicsReportController extends AbstractAdminWeeklyReportController
{
    private const DEFAULT_EXTERNAL_API_URL = 'http://external_api_service:8087';
    private const MECHANICS_SUMMARY_PATH = '/spa/api/external-api/buh/mechanics-summary';

    private const FUEL_ROOT_METRIC_KEY = 'mechanic_fuel_cost';
    private const LUBRICANTS_ROOT_METRIC_KEY = 'mechanic_lubricants_cost';

    private const SECTIONS = ['fuel', 'lubricants'];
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

    #[Route('/preview', name: 'spa_api_analytics_admin_mechanics_reports_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $boardContext = $this->resolveMechanicsBoardContext();
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'metricMap' => $metricMap] = $boardContext;

        $summary = $this->fetchMechanicsSummary($payload, $request->headers->get('Authorization'));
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
            $fuelKey = 'mechanic_fuel_cost_' . $slug;
            $branches[] = [
                'slug' => $slug,
                'label' => isset($metricMap[$fuelKey])
                    ? ($metricMap[$fuelKey]->getMetric()?->getName() ?: $fallbackLabel)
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
            'fuelAccounts' => $summary['fuelAccounts'] ?? [],
            'lubricantsAccounts' => $summary['lubricantsAccounts'] ?? [],
            'branches' => $branches,
            'weeks' => $weeksPayload,
            'warnings' => \is_array($summary['warnings'] ?? null) ? array_values($summary['warnings']) : [],
        ]);
    }

    #[Route('/generate', name: 'spa_api_analytics_admin_mechanics_reports_generate', methods: ['POST'])]
    public function generate(Request $request, #[CurrentUser] ?User $currentUser): JsonResponse
    {
        if (!$currentUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $boardContext = $this->resolveMechanicsBoardContext();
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

        $summary = $this->fetchMechanicsSummary($payload, $request->headers->get('Authorization'));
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
        $fuelRootVm = $metricMap[self::FUEL_ROOT_METRIC_KEY];
        $lubricantsRootVm = $metricMap[self::LUBRICANTS_ROOT_METRIC_KEY];
        $fuelAccountCodes = array_column($summary['fuelAccounts'] ?? [], 'code');
        $lubricantsAccountCodes = array_column($summary['lubricantsAccounts'] ?? [], 'code');

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $metricMap,
                $fuelRootVm,
                $lubricantsRootVm,
                $fuelAccountCodes,
                $lubricantsAccountCodes,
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
                        [$fuelRootVm, 'fuel'],
                        [$lubricantsRootVm, 'lubricants'],
                    ] as [$rootVm, $sectionKey]) {
                        $values[$rootVm->getId()] = $this->formatDecimal((float) $week[$sectionKey]['grandTotal']);
                        foreach ($week[$sectionKey]['rows'] as $row) {
                            $values[$metricMap[$row['metricKey']]->getId()] = $this->formatDecimal((float) $row['total']);
                        }
                    }

                    $notes = [
                        $fuelRootVm->getId() => $this->buildNotesTree(
                            $turnoverPeriodText,
                            'turnover_dt',
                            $fuelAccountCodes,
                            $week['fuel']['accountTotals'] ?? [],
                        ),
                        $lubricantsRootVm->getId() => $this->buildNotesTree(
                            $turnoverPeriodText,
                            'turnover_kt',
                            $lubricantsAccountCodes,
                            $week['lubricants']['accountTotals'] ?? [],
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
    private function fetchMechanicsSummary(array $payload, ?string $authorization): array|JsonResponse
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
            $response = $this->httpClient->request('POST', $baseUrl . self::MECHANICS_SUMMARY_PATH, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $authHeader,
                ],
                'json' => [
                    'dateFrom' => $payload['dateFrom'] ?? null,
                    'dateTo' => $payload['dateTo'] ?? null,
                    'fuelAccounts' => $payload['fuelAccounts'] ?? null,
                    'lubricantsAccounts' => $payload['lubricantsAccounts'] ?? null,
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
    private function resolveMechanicsBoardContext(): array|JsonResponse
    {
        $requiredKeys = [
            self::FUEL_ROOT_METRIC_KEY,
            self::LUBRICANTS_ROOT_METRIC_KEY,
        ];
        foreach (self::BRANCH_SLUGS as $slug) {
            $requiredKeys[] = 'mechanic_fuel_cost_' . $slug;
            $requiredKeys[] = 'mechanic_lubricants_cost_' . $slug;
        }

        return $this->resolveWeeklyBoardContext(AnalyticsCategory::Mechanics, $requiredKeys);
    }

    /**
     * @param list<string>             $accountCodes
     * @param array<string, float|int> $accountTotals
     *
     * @return list<array{key: string, value: string, children: list<mixed>}>
     */
    private function buildNotesTree(
        string $turnoverPeriodText,
        string $valueField,
        array $accountCodes,
        array $accountTotals,
    ): array {
        return [
            ['key' => 'Источник', 'value' => '1С БУХ', 'children' => []],
            ['key' => 'Период оборота', 'value' => $turnoverPeriodText, 'children' => []],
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

    private function formatDecimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
