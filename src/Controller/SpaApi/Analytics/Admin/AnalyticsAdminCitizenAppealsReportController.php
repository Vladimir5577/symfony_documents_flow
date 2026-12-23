<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Entity\Analytics\AnalyticsBoard;
use App\Entity\Analytics\AnalyticsBoardVersionMetric;
use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\Analytics\AnalyticsReport;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsCategory;
use App\Enum\Analytics\AnalyticsPeriodType;
use App\Repository\Analytics\AnalyticsBoardRepository;
use App\Repository\Analytics\AnalyticsPeriodRepository;
use App\Repository\Analytics\AnalyticsReportRepository;
use App\Repository\User\UserRepository;
use App\Service\Analytics\ApproveReportService;
use App\Service\Analytics\FillReportValueService;
use App\Service\ApiExternal\CitizenAppeal\CitizenAppealApiService;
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

#[Route('/spa/api/analytics/admin/citizen-appeals-reports')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminCitizenAppealsReportController extends AbstractAdminWeeklyReportController
{
    private const DEFAULT_EXTERNAL_API_URL = 'http://external_api_service:8087';
    private const VOICEMAIL_MESSAGES_PATH = '/spa/api/external-api/voicemail/messages';
    private const FREEPBX_REPORT_PATH = '/spa/api/external-api/freepbx/report';
    private const MAX_RANGE_DAYS = 31;

    private const API_PAGE_LIMIT = 100;
    private const MAX_PAGES = 500;

    private const SECTION_PUBLIC_REQUESTS = 'publicRequests';
    private const SECTION_VOICEMAIL = 'voicemail';
    private const SECTION_UNPROCESSED = 'voicemailUnprocessed';
    private const SECTION_CALLS = 'calls';
    private const SECTION_CALLS_UNANSWERED = 'callsUnanswered';
    private const ALL_SECTIONS = [
        self::SECTION_PUBLIC_REQUESTS,
        self::SECTION_VOICEMAIL,
        self::SECTION_UNPROCESSED,
        self::SECTION_CALLS,
        self::SECTION_CALLS_UNANSWERED,
    ];

    private const PUBLIC_REQUEST_ROOT_KEY = 'citizen_appeal_public_request_total';
    private const VOICEMAIL_ROOT_KEY = 'citizen_appeal_voicemail_total';
    private const UNPROCESSED_ROOT_KEY = 'citizen_appeal_voicemail_unprocessed_total';
    private const CALLS_ROOT_KEY = 'citizen_appeal_calls_total';
    private const CALLS_UNANSWERED_ROOT_KEY = 'citizen_appeal_calls_unanswered_total';

    private const BRANCH_SLUGS = ['donetsk', 'makeevka', 'mariupol', 'gorlovka', 'enakievo', 'shakhtersk'];

    private const CALL_BRANCH_SLUGS = [
        'donetsk',
        'makeevka',
        'mariupol',
        'gorlovka',
        'enakievo',
        'shakhtersk',
        'appeals_dept',
        'clients_dept',
    ];

    /** @var array<string, string> */
    private const BRANCH_FALLBACK_LABELS = [
        'donetsk'    => 'Донецкий филиал',
        'makeevka'   => 'Макеевский филиал',
        'mariupol'   => 'Мариупольский филиал',
        'gorlovka'   => 'Горловский филиал',
        'enakievo'   => 'Енакиевский филиал',
        'shakhtersk' => 'Шахтёрский филиал',
    ];

    /** @var array<string, string> */
    private const CALL_BRANCH_FALLBACK_LABELS = [
        'donetsk'      => 'Донецкий филиал',
        'makeevka'     => 'Макеевский филиал',
        'mariupol'     => 'Мариупольский филиал',
        'gorlovka'     => 'Горловский филиал',
        'enakievo'     => 'Енакиевский филиал',
        'shakhtersk'   => 'Шахтёрский филиал',
        'appeals_dept' => 'Отдел обращений',
        'clients_dept' => 'Абонентский отдел',
    ];

    /** @var array<string, list<string>> Внутренние номера FreePBX (dst) по подразделениям доски */
    private const CALL_NUMBERS_BY_BRANCH = [
        'donetsk'      => ['151'],
        'makeevka'     => ['251', '851'],
        'mariupol'     => ['451'],
        'gorlovka'     => ['651'],
        'enakievo'     => ['551'],
        'shakhtersk'   => ['351'],
        'appeals_dept' => ['100'],
        'clients_dept' => ['099'],
    ];

    /** @var array<string, array<string, string>> Объединённые номера FreePBX для разбивки в пояснениях */
    private const CALL_MERGED_EXTENSIONS = [
        'makeevka' => [
            '251' => 'Макеевский филиал (251)',
            '851' => 'Ясиноватая (851)',
        ],
    ];

    /** @var array<string, string> Подсказка номеров FreePBX по подразделениям */
    private const CALL_BRANCH_NOTES = [
        'donetsk'      => '151',
        'makeevka'     => '251 + 851',
        'mariupol'     => '451',
        'gorlovka'     => '651',
        'enakievo'     => '551',
        'shakhtersk'   => '351',
        'appeals_dept' => '100',
        'clients_dept' => '099',
    ];

    private const FREEPBX_REQUEST_NUMBERS = '151,251,851,451,651,551,351,100,099';

    /** @var array<string, string> Нормализованный slug города don_snab => slug филиала */
    private const CITY_TO_BRANCH_MAP = [
        'donetsk'      => 'donetsk',
        'makeyevka'    => 'makeevka',
        'yasinovataya' => 'makeevka',
        'mariupol'     => 'mariupol',
        'gorlovka'     => 'gorlovka',
        'enakievo'     => 'enakievo',
        'shakhtersk'   => 'shakhtersk',
        'amvrosievka'  => 'shakhtersk',
        'torez'        => 'shakhtersk',
    ];

    /** @var array<string, array<string, string>> Филиалы, объединяющие несколько городов в /citizen-appeals */
    private const MERGED_BRANCH_CITIES = [
        'makeevka' => [
            'makeyevka'    => 'Макеевка',
            'yasinovataya' => 'Ясиноватая',
        ],
        'shakhtersk' => [
            'shakhtersk'  => 'Шахтёрск',
            'amvrosievka' => 'Амвросиевка',
            'torez'       => 'Торез',
        ],
    ];

    /** @var array<string, string> Подсказка диапазонов ящиков голосовой почты по филиалам */
    private const VOICEMAIL_BRANCH_NOTES = [
        'donetsk'    => '100–199',
        'makeevka'   => '200–299, 800–899',
        'mariupol'   => '400–499',
        'gorlovka'   => '600–699',
        'enakievo'   => '500–599',
        'shakhtersk' => '300–399, 700–799',
    ];

    /** @var array<string, true> Ящики голосовой почты, полностью исключаемые из отчётов */
    private const SKIP_VOICEMAIL_MAILBOXES = [
        '051' => true,
        '082' => true,
    ];

    public function __construct(
        EntityManagerInterface $em,
        AnalyticsBoardRepository $boardRepository,
        AnalyticsPeriodRepository $periodRepository,
        AnalyticsReportRepository $reportRepository,
        UserRepository $userRepository,
        FillReportValueService $fillService,
        ApproveReportService $approveService,
        private readonly CitizenAppealApiService $citizenAppealApi,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%external_api_service_url%')]
        private readonly ?string $externalApiUrl = null,
    ) {
        parent::__construct($em, $boardRepository, $periodRepository, $reportRepository, $userRepository, $fillService, $approveService);
    }

    #[Route('/preview', name: 'spa_api_analytics_admin_citizen_appeals_reports_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $sections = $this->resolveSections($payload);
        if ($sections instanceof JsonResponse) {
            return $sections;
        }

        $range = $this->resolveTargetWeeksWithDayLimit($payload);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        ['dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'weeks' => $weeks, 'tz' => $tz] = $range;

        $needPublicRequests = \in_array(self::SECTION_PUBLIC_REQUESTS, $sections, true);
        $needVoicemail = \in_array(self::SECTION_VOICEMAIL, $sections, true);
        $needUnprocessed = \in_array(self::SECTION_UNPROCESSED, $sections, true);
        $needCalls = \in_array(self::SECTION_CALLS, $sections, true);
        $needCallsUnanswered = \in_array(self::SECTION_CALLS_UNANSWERED, $sections, true);
        $isPartial = \count($sections) < \count(self::ALL_SECTIONS);
        $requiredRootKeys = $this->requiredRootKeysForSections($sections);

        $boardContext = $this->resolveWeeklyBoardContext(
            AnalyticsCategory::CitizenAppeal,
            $requiredRootKeys,
        );
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $metricMap] = $boardContext;

        if ($isPartial) {
            $incompatibilities = $this->findPartialVersionIncompatibilities($board, $weeks, $requiredRootKeys);
            if ($incompatibilities !== []) {
                return $this->json(
                    [
                        'error' => sprintf(
                            'Нельзя частично обновить отчёты старой версии доски: %s. Выберите все разделы для перезаписи на актуальную версию (v%d).',
                            implode('; ', $incompatibilities),
                            $activeVersion->getVersionNumber(),
                        ),
                    ],
                    Response::HTTP_CONFLICT,
                );
            }
        }

        $publicAggregated = null;
        if ($needPublicRequests) {
            $publicAggregated = $this->fetchAndAggregatePublicRequests($weeks, $tz);
            if ($publicAggregated instanceof JsonResponse) {
                return $publicAggregated;
            }
        }

        $voicemailAggregated = null;
        if ($needVoicemail || $needUnprocessed) {
            $voicemailAggregated = $this->fetchAndAggregateVoicemail($weeks, $tz, $request->headers->get('Authorization'));
            if ($voicemailAggregated instanceof JsonResponse) {
                return $voicemailAggregated;
            }
        }

        $callsAggregated = null;
        if ($needCalls || $needCallsUnanswered) {
            $callsAggregated = $this->fetchAndAggregateCalls($weeks, $request->headers->get('Authorization'));
            if ($callsAggregated instanceof JsonResponse) {
                return $callsAggregated;
            }
        }

        $mondayDates = array_map(
            static fn (\DateTimeImmutable $monday): \DateTimeImmutable => new \DateTimeImmutable($monday->format('Y-m-d')),
            $weeks,
        );
        $existingReportsByMonday = $this->findExistingReportsByStartDate($board, $mondayDates);

        $branches = [];
        foreach (self::BRANCH_SLUGS as $slug) {
            $fallbackLabel = self::BRANCH_FALLBACK_LABELS[$slug];
            $mergedCities = self::MERGED_BRANCH_CITIES[$slug] ?? null;
            $branches[] = [
                'slug' => $slug,
                'label' => $this->resolveBranchLabel($metricMap, $slug, $fallbackLabel),
                'publicRequestNote' => $mergedCities !== null ? implode(' + ', array_values($mergedCities)) : null,
                'voicemailNote' => self::VOICEMAIL_BRANCH_NOTES[$slug],
            ];
        }

        $callBranches = [];
        foreach (self::CALL_BRANCH_SLUGS as $slug) {
            $callBranches[] = [
                'slug' => $slug,
                'label' => $this->resolveCallBranchLabel($metricMap, $slug, self::CALL_BRANCH_FALLBACK_LABELS[$slug]),
                'note' => self::CALL_BRANCH_NOTES[$slug],
            ];
        }

        $missingChildKeys = array_values(array_diff(
            $this->expectedChildKeysForSections($sections),
            array_keys($metricMap),
        ));

        $warnings = [];
        if ($missingChildKeys !== []) {
            $warnings[] = sprintf(
                'В активной версии доски (v%d) отсутствуют дочерние метрики: %s. Они будут пропущены при сохранении.',
                $activeVersion->getVersionNumber(),
                implode(', ', $missingChildKeys),
            );
        }
        if ($publicAggregated !== null) {
            foreach ($publicAggregated['unknown'] as $city => $ids) {
                $warnings[] = sprintf(
                    'Неизвестный город в обращениях «%s» (обращения: %s) — учтены в «Обращения — Всего», но не попали в филиалы.',
                    $city,
                    $this->formatWarningIds($ids),
                );
            }
        }
        if ($voicemailAggregated !== null) {
            foreach ($voicemailAggregated['unknown'] as $mailbox => $ids) {
                $warnings[] = sprintf(
                    'Неизвестный ящик голосовой почты «%s» (сообщения: %s) — учтены в «Голосовые — Всего», но не попали в филиалы.',
                    $mailbox,
                    $this->formatWarningIds($ids),
                );
            }
        }

        $weeksPayload = [];
        foreach ($weeks as $monday) {
            $periodCandidate = AnalyticsPeriod::forIsoWeek((int) $monday->format('o'), (int) $monday->format('W'));
            $mondayKey = $periodCandidate->getStartDate()->format('Y-m-d');

            $publicSection = null;
            if ($publicAggregated !== null) {
                $publicWeek = $publicAggregated['counts'][$mondayKey];
                $publicCityWeek = $publicAggregated['cityCounts'][$mondayKey];
                $publicBreakdown = [];
                foreach (self::MERGED_BRANCH_CITIES as $slug => $cities) {
                    $parts = [];
                    foreach ($cities as $citySlug => $cityLabel) {
                        $parts[] = [
                            'label' => $cityLabel,
                            'count' => $publicCityWeek[$citySlug] ?? 0,
                        ];
                    }
                    $publicBreakdown[$slug] = $parts;
                }
                $publicSection = [
                    'total' => $publicWeek['total'],
                    'byBranch' => $publicWeek['branches'],
                    'breakdown' => $publicBreakdown,
                ];
            }

            $voicemailSection = null;
            if ($needVoicemail && $voicemailAggregated !== null) {
                $vmWeek = $voicemailAggregated['allCounts'][$mondayKey];
                $voicemailSection = [
                    'total' => $vmWeek['total'],
                    'byBranch' => $vmWeek['branches'],
                    'breakdown' => $this->formatMailboxBreakdown($voicemailAggregated['allMailboxes'][$mondayKey]),
                ];
            }

            $unprocessedSection = null;
            if ($needUnprocessed && $voicemailAggregated !== null) {
                $unprocWeek = $voicemailAggregated['unprocessedCounts'][$mondayKey];
                $unprocessedSection = [
                    'total' => $unprocWeek['total'],
                    'byBranch' => $unprocWeek['branches'],
                    'breakdown' => $this->formatMailboxBreakdown($voicemailAggregated['unprocessedMailboxes'][$mondayKey]),
                ];
            }

            $callsSection = null;
            if ($needCalls && $callsAggregated !== null) {
                $callsWeek = $callsAggregated['totalCounts'][$mondayKey];
                $callsSection = [
                    'total' => $callsWeek['total'],
                    'byBranch' => $callsWeek['branches'],
                    'breakdown' => $this->formatCallExtensionsBreakdown($callsAggregated['totalExtCounts'][$mondayKey]),
                ];
            }

            $callsUnansweredSection = null;
            if ($needCallsUnanswered && $callsAggregated !== null) {
                $callsUnansweredWeek = $callsAggregated['unansweredCounts'][$mondayKey];
                $callsUnansweredSection = [
                    'total' => $callsUnansweredWeek['total'],
                    'byBranch' => $callsUnansweredWeek['branches'],
                    'breakdown' => $this->formatCallExtensionsBreakdown($callsAggregated['unansweredExtCounts'][$mondayKey]),
                ];
            }

            $weeksPayload[] = [
                'period' => [
                    'startDate' => $mondayKey,
                    'endDate' => $periodCandidate->getEndDate()->format('Y-m-d'),
                    'humanLabel' => $periodCandidate->getHumanLabel(),
                    'displayLabel' => $periodCandidate->getDisplayLabel(),
                ],
                'publicRequests' => $publicSection,
                'voicemail' => $voicemailSection,
                'voicemailUnprocessed' => $unprocessedSection,
                'calls' => $callsSection,
                'callsUnanswered' => $callsUnansweredSection,
                'existingReport' => $existingReportsByMonday[$mondayKey] ?? null,
            ];
        }

        return $this->json([
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'sections' => $sections,
            'branches' => $branches,
            'callBranches' => $callBranches,
            'weeks' => $weeksPayload,
            'warnings' => $warnings,
        ]);
    }

    #[Route('/generate', name: 'spa_api_analytics_admin_citizen_appeals_reports_generate', methods: ['POST'])]
    public function generate(Request $request, #[CurrentUser] ?User $currentUser): JsonResponse
    {
        if (!$currentUser instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $sections = $this->resolveSections($payload);
        if ($sections instanceof JsonResponse) {
            return $sections;
        }

        $range = $this->resolveTargetWeeksWithDayLimit($payload);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        ['dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'weeks' => $weeks, 'tz' => $tz] = $range;

        $needPublicRequests = \in_array(self::SECTION_PUBLIC_REQUESTS, $sections, true);
        $needVoicemail = \in_array(self::SECTION_VOICEMAIL, $sections, true);
        $needUnprocessed = \in_array(self::SECTION_UNPROCESSED, $sections, true);
        $needCalls = \in_array(self::SECTION_CALLS, $sections, true);
        $needCallsUnanswered = \in_array(self::SECTION_CALLS_UNANSWERED, $sections, true);
        $isPartial = \count($sections) < \count(self::ALL_SECTIONS);
        $requiredRootKeys = $this->requiredRootKeysForSections($sections);

        $boardContext = $this->resolveWeeklyBoardContext(
            AnalyticsCategory::CitizenAppeal,
            $requiredRootKeys,
        );
        if ($boardContext instanceof JsonResponse) {
            return $boardContext;
        }

        ['board' => $board, 'version' => $activeVersion, 'metricMap' => $activeMetricMap] = $boardContext;

        if ($isPartial) {
            $incompatibilities = $this->findPartialVersionIncompatibilities($board, $weeks, $requiredRootKeys);
            if ($incompatibilities !== []) {
                return $this->json(
                    [
                        'error' => sprintf(
                            'Нельзя частично обновить отчёты старой версии доски: %s. Выберите все разделы для перезаписи на актуальную версию (v%d).',
                            implode('; ', $incompatibilities),
                            $activeVersion->getVersionNumber(),
                        ),
                    ],
                    Response::HTTP_CONFLICT,
                );
            }
        }

        $author = $this->resolveFirstAdmin();
        if (!$author instanceof User) {
            return $this->json(
                ['error' => 'Не найден ни один пользователь с ролью ROLE_ADMIN для поля created_by.'],
                Response::HTTP_CONFLICT,
            );
        }

        $publicAggregated = null;
        if ($needPublicRequests) {
            $publicAggregated = $this->fetchAndAggregatePublicRequests($weeks, $tz);
            if ($publicAggregated instanceof JsonResponse) {
                return $publicAggregated;
            }
        }

        $voicemailAggregated = null;
        if ($needVoicemail || $needUnprocessed) {
            $voicemailAggregated = $this->fetchAndAggregateVoicemail($weeks, $tz, $request->headers->get('Authorization'));
            if ($voicemailAggregated instanceof JsonResponse) {
                return $voicemailAggregated;
            }
        }

        $callsAggregated = null;
        if ($needCalls || $needCallsUnanswered) {
            $callsAggregated = $this->fetchAndAggregateCalls($weeks, $request->headers->get('Authorization'));
            if ($callsAggregated instanceof JsonResponse) {
                return $callsAggregated;
            }
        }

        $confirm = (bool) ($payload['confirm'] ?? false);

        try {
            $result = $this->em->wrapInTransaction(function () use (
                $board,
                $activeVersion,
                $activeMetricMap,
                $weeks,
                $needPublicRequests,
                $needVoicemail,
                $needUnprocessed,
                $needCalls,
                $needCallsUnanswered,
                $isPartial,
                $requiredRootKeys,
                $publicAggregated,
                $voicemailAggregated,
                $callsAggregated,
                $author,
                $currentUser,
                $confirm,
            ): array {
                $createdCount = 0;
                $overwrittenCount = 0;
                $reports = [];

                foreach ($weeks as $monday) {
                    $weekKey = $monday->format('Y-m-d');
                    $targetMetricMap = $activeMetricMap;

                    if ($isPartial) {
                        $period = $this->getOrCreateWeeklyPeriod($monday);
                        $existing = $this->reportRepository->findOneBy([
                            'board' => $board,
                            'period' => $period,
                        ]);
                        if ($existing instanceof AnalyticsReport && $existing->getBoardVersion() !== null) {
                            $targetMetricMap = $this->indexVersionMetrics($existing->getBoardVersion());
                            $missingRootKeys = array_values(array_filter(
                                $requiredRootKeys,
                                static fn (string $key): bool => !isset($targetMetricMap[$key]),
                            ));
                            if ($missingRootKeys !== []) {
                                throw new \RuntimeException(sprintf(
                                    'Отчёт #%d (%s, v%d) не содержит метрик: %s. Выберите все разделы для перезаписи на актуальную версию (v%d).',
                                    $existing->getId(),
                                    $period->getHumanLabel(),
                                    $existing->getBoardVersion()->getVersionNumber(),
                                    implode(', ', $missingRootKeys),
                                    $activeVersion->getVersionNumber(),
                                ));
                            }
                        }
                    }

                    $valuesByKey = [];
                    $notes = [];

                    if ($needPublicRequests && $publicAggregated !== null) {
                        $publicWeek = $publicAggregated['counts'][$weekKey];
                        $publicCityWeek = $publicAggregated['cityCounts'][$weekKey];
                        $valuesByKey[self::PUBLIC_REQUEST_ROOT_KEY] = $publicWeek['total'];
                        foreach (self::BRANCH_SLUGS as $slug) {
                            $valuesByKey['citizen_appeal_public_request_' . $slug] = $publicWeek['branches'][$slug] ?? 0;
                        }
                        foreach (self::MERGED_BRANCH_CITIES as $slug => $cities) {
                            $vm = $targetMetricMap['citizen_appeal_public_request_' . $slug] ?? null;
                            if ($vm !== null && $vm->getId() !== null) {
                                $notes[$vm->getId()] = $this->buildMergedBranchNotes($cities, $publicCityWeek);
                            }
                        }
                    }

                    if ($needVoicemail && $voicemailAggregated !== null) {
                        $vmWeek = $voicemailAggregated['allCounts'][$weekKey];
                        $vmMailboxesWeek = $voicemailAggregated['allMailboxes'][$weekKey];
                        $valuesByKey[self::VOICEMAIL_ROOT_KEY] = $vmWeek['total'];
                        foreach (self::BRANCH_SLUGS as $slug) {
                            $valuesByKey['citizen_appeal_voicemail_' . $slug] = $vmWeek['branches'][$slug] ?? 0;
                            $vm = $targetMetricMap['citizen_appeal_voicemail_' . $slug] ?? null;
                            $boxes = $vmMailboxesWeek[$slug] ?? [];
                            if ($vm !== null && $vm->getId() !== null && $boxes !== []) {
                                $notes[$vm->getId()] = $this->buildMailboxNotes($boxes);
                            }
                        }
                    }

                    if ($needUnprocessed && $voicemailAggregated !== null) {
                        $unprocWeek = $voicemailAggregated['unprocessedCounts'][$weekKey];
                        $unprocMailboxesWeek = $voicemailAggregated['unprocessedMailboxes'][$weekKey];
                        $valuesByKey[self::UNPROCESSED_ROOT_KEY] = $unprocWeek['total'];
                        foreach (self::BRANCH_SLUGS as $slug) {
                            $valuesByKey['citizen_appeal_voicemail_unprocessed_' . $slug] = $unprocWeek['branches'][$slug] ?? 0;
                            $vm = $targetMetricMap['citizen_appeal_voicemail_unprocessed_' . $slug] ?? null;
                            $boxes = $unprocMailboxesWeek[$slug] ?? [];
                            if ($vm !== null && $vm->getId() !== null && $boxes !== []) {
                                $notes[$vm->getId()] = $this->buildMailboxNotes($boxes);
                            }
                        }
                    }

                    if ($needCalls && $callsAggregated !== null) {
                        $callsWeek = $callsAggregated['totalCounts'][$weekKey];
                        $callsExtWeek = $callsAggregated['totalExtCounts'][$weekKey];
                        $valuesByKey[self::CALLS_ROOT_KEY] = $callsWeek['total'];
                        foreach (self::CALL_BRANCH_SLUGS as $slug) {
                            $valuesByKey['citizen_appeal_calls_' . $slug] = $callsWeek['branches'][$slug] ?? 0;
                        }
                        foreach (self::CALL_MERGED_EXTENSIONS as $slug => $extensions) {
                            $vm = $targetMetricMap['citizen_appeal_calls_' . $slug] ?? null;
                            if ($vm !== null && $vm->getId() !== null) {
                                $notes[$vm->getId()] = $this->buildMergedBranchNotes($extensions, $callsExtWeek);
                            }
                        }
                    }

                    if ($needCallsUnanswered && $callsAggregated !== null) {
                        $callsUnansweredWeek = $callsAggregated['unansweredCounts'][$weekKey];
                        $callsUnansweredExtWeek = $callsAggregated['unansweredExtCounts'][$weekKey];
                        $valuesByKey[self::CALLS_UNANSWERED_ROOT_KEY] = $callsUnansweredWeek['total'];
                        foreach (self::CALL_BRANCH_SLUGS as $slug) {
                            $valuesByKey['citizen_appeal_calls_unanswered_' . $slug] = $callsUnansweredWeek['branches'][$slug] ?? 0;
                        }
                        foreach (self::CALL_MERGED_EXTENSIONS as $slug => $extensions) {
                            $vm = $targetMetricMap['citizen_appeal_calls_unanswered_' . $slug] ?? null;
                            if ($vm !== null && $vm->getId() !== null) {
                                $notes[$vm->getId()] = $this->buildMergedBranchNotes($extensions, $callsUnansweredExtWeek);
                            }
                        }
                    }

                    $values = [];
                    foreach ($valuesByKey as $businessKey => $count) {
                        $vm = $targetMetricMap[$businessKey] ?? null;
                        if ($vm !== null && $vm->getId() !== null) {
                            $values[$vm->getId()] = (string) $count;
                        }
                    }

                    $saved = $this->upsertWeeklyReport(
                        $board,
                        $activeVersion,
                        $monday,
                        $values,
                        $notes,
                        $author,
                        $currentUser,
                        $confirm,
                        partial: $isPartial,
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
     * @return list<string>|JsonResponse
     */
    private function resolveSections(array $payload): array|JsonResponse
    {
        if (!\array_key_exists('sections', $payload) || $payload['sections'] === null) {
            return self::ALL_SECTIONS;
        }

        if (!\is_array($payload['sections'])) {
            return $this->json(
                ['error' => 'Параметр sections должен быть массивом разделов.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $allowed = array_flip(self::ALL_SECTIONS);
        $selectedSet = [];
        foreach ($payload['sections'] as $rawSection) {
            if (!\is_string($rawSection) || !isset($allowed[$rawSection])) {
                return $this->json(
                    ['error' => sprintf('Неизвестный раздел данных: %s.', \is_scalar($rawSection) ? (string) $rawSection : '<invalid>')],
                    Response::HTTP_BAD_REQUEST,
                );
            }
            $selectedSet[$rawSection] = true;
        }

        $ordered = array_values(array_filter(
            self::ALL_SECTIONS,
            static fn (string $section): bool => isset($selectedSet[$section]),
        ));
        if ($ordered === []) {
            return $this->json(
                ['error' => 'Выберите хотя бы один раздел данных для загрузки.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        return $ordered;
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
    private function resolveTargetWeeksWithDayLimit(array $payload): array|JsonResponse
    {
        $tz = new \DateTimeZone(static::REPORT_TIMEZONE);
        $fromDate = $this->parseDate(\is_string($payload['dateFrom'] ?? null) ? trim($payload['dateFrom']) : '', $tz);
        $toDate = $this->parseDate(\is_string($payload['dateTo'] ?? null) ? trim($payload['dateTo']) : '', $tz);
        if ($fromDate instanceof \DateTimeImmutable && $toDate instanceof \DateTimeImmutable && $toDate >= $fromDate) {
            $days = (int) $fromDate->diff($toDate)->days + 1;
            if ($days > self::MAX_RANGE_DAYS) {
                return $this->json(
                    [
                        'error' => sprintf(
                            'Максимальный период выгрузки — %d день (выбрано %d).',
                            self::MAX_RANGE_DAYS,
                            $days,
                        ),
                    ],
                    Response::HTTP_BAD_REQUEST,
                );
            }
        }

        return $this->resolveTargetWeeks($payload);
    }

    /**
     * @param list<string> $sections
     *
     * @return list<string>
     */
    private function requiredRootKeysForSections(array $sections): array
    {
        $keys = [];
        if (\in_array(self::SECTION_PUBLIC_REQUESTS, $sections, true)) {
            $keys[] = self::PUBLIC_REQUEST_ROOT_KEY;
        }
        if (\in_array(self::SECTION_VOICEMAIL, $sections, true)) {
            $keys[] = self::VOICEMAIL_ROOT_KEY;
        }
        if (\in_array(self::SECTION_UNPROCESSED, $sections, true)) {
            $keys[] = self::UNPROCESSED_ROOT_KEY;
        }
        if (\in_array(self::SECTION_CALLS, $sections, true)) {
            $keys[] = self::CALLS_ROOT_KEY;
        }
        if (\in_array(self::SECTION_CALLS_UNANSWERED, $sections, true)) {
            $keys[] = self::CALLS_UNANSWERED_ROOT_KEY;
        }

        return $keys;
    }

    /**
     * @param list<\DateTimeImmutable> $weeks
     * @param list<string>             $requiredRootKeys
     *
     * @return list<string>
     */
    private function findPartialVersionIncompatibilities(
        AnalyticsBoard $board,
        array $weeks,
        array $requiredRootKeys,
    ): array {
        $mondayDates = array_map(
            static fn (\DateTimeImmutable $monday): \DateTimeImmutable => new \DateTimeImmutable($monday->format('Y-m-d')),
            $weeks,
        );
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

        $versionMetricsCache = [];
        $issues = [];
        foreach ($reports as $report) {
            $version = $report->getBoardVersion();
            if ($version === null || $version->getId() === null) {
                continue;
            }
            $metricMap = $versionMetricsCache[$version->getId()] ??= $this->indexVersionMetrics($version);
            $missing = array_values(array_filter(
                $requiredRootKeys,
                static fn (string $key): bool => !isset($metricMap[$key]),
            ));
            if ($missing !== []) {
                $issues[] = sprintf(
                    '#%d (%s, v%d — нет %s)',
                    $report->getId(),
                    $report->getPeriod()?->getHumanLabel() ?? '—',
                    $version->getVersionNumber(),
                    implode(', ', $missing),
                );
            }
        }

        return $issues;
    }

    /**
     * @param list<string> $sections
     *
     * @return list<string>
     */
    private function expectedChildKeysForSections(array $sections): array
    {
        $keys = [];
        foreach (self::BRANCH_SLUGS as $slug) {
            if (\in_array(self::SECTION_PUBLIC_REQUESTS, $sections, true)) {
                $keys[] = 'citizen_appeal_public_request_' . $slug;
            }
            if (\in_array(self::SECTION_VOICEMAIL, $sections, true)) {
                $keys[] = 'citizen_appeal_voicemail_' . $slug;
            }
            if (\in_array(self::SECTION_UNPROCESSED, $sections, true)) {
                $keys[] = 'citizen_appeal_voicemail_unprocessed_' . $slug;
            }
        }
        foreach (self::CALL_BRANCH_SLUGS as $slug) {
            if (\in_array(self::SECTION_CALLS, $sections, true)) {
                $keys[] = 'citizen_appeal_calls_' . $slug;
            }
            if (\in_array(self::SECTION_CALLS_UNANSWERED, $sections, true)) {
                $keys[] = 'citizen_appeal_calls_unanswered_' . $slug;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, AnalyticsBoardVersionMetric> $metricMap
     */
    private function resolveBranchLabel(array $metricMap, string $slug, string $fallbackLabel): string
    {
        foreach ([
            'citizen_appeal_public_request_' . $slug,
            'citizen_appeal_voicemail_' . $slug,
            'citizen_appeal_voicemail_unprocessed_' . $slug,
        ] as $metricKey) {
            if (isset($metricMap[$metricKey])) {
                $name = $metricMap[$metricKey]->getMetric()?->getName();
                if ($name !== null && $name !== '') {
                    return $name;
                }
            }
        }

        return $fallbackLabel;
    }

    /**
     * @param array<string, AnalyticsBoardVersionMetric> $metricMap
     */
    private function resolveCallBranchLabel(array $metricMap, string $slug, string $fallbackLabel): string
    {
        foreach ([
            'citizen_appeal_calls_' . $slug,
            'citizen_appeal_calls_unanswered_' . $slug,
        ] as $metricKey) {
            if (isset($metricMap[$metricKey])) {
                $name = $metricMap[$metricKey]->getMetric()?->getName();
                if ($name !== null && $name !== '') {
                    return $name;
                }
            }
        }

        return $fallbackLabel;
    }

    /**
     * @param array<string, int> $extCounts
     *
     * @return array<string, list<array{label: string, count: int}>>|\stdClass
     */
    private function formatCallExtensionsBreakdown(array $extCounts): array|\stdClass
    {
        $result = [];
        foreach (self::CALL_MERGED_EXTENSIONS as $slug => $extensions) {
            $parts = [];
            foreach ($extensions as $code => $label) {
                $parts[] = [
                    'label' => $label,
                    'count' => $extCounts[$code] ?? 0,
                ];
            }
            $result[$slug] = $parts;
        }

        return $result === [] ? new \stdClass() : $result;
    }

    /**
     * @param array<string, array<string, int>> $mailboxesBySlug
     *
     * @return array<string, list<array{label: string, count: int}>>|\stdClass
     */
    private function formatMailboxBreakdown(array $mailboxesBySlug): array|\stdClass
    {
        $result = [];
        foreach (self::BRANCH_SLUGS as $slug) {
            $boxes = $mailboxesBySlug[$slug] ?? [];
            if ($boxes === []) {
                continue;
            }
            ksort($boxes, SORT_STRING);
            $parts = [];
            foreach ($boxes as $box => $count) {
                $parts[] = ['label' => (string) $box, 'count' => $count];
            }
            $result[$slug] = $parts;
        }

        return $result === [] ? new \stdClass() : $result;
    }

    /**
     * @param array<string, string> $cities
     * @param array<string, int>    $weekCityCounts
     *
     * @return list<array{key: string, value: string, children: list<array{key: string, value: string, children: list<mixed>}>}>
     */
    private function buildMergedBranchNotes(array $cities, array $weekCityCounts): array
    {
        $children = [];
        foreach ($cities as $citySlug => $cityLabel) {
            $children[] = [
                'key' => $cityLabel,
                'value' => (string) ($weekCityCounts[$citySlug] ?? 0),
                'children' => [],
            ];
        }

        return [
            [
                'key' => 'Состав филиала',
                'value' => implode(' + ', array_values($cities)),
                'children' => $children,
            ],
        ];
    }

    /**
     * @param array<string, int> $mailboxCounts
     *
     * @return list<array{key: string, value: string, children: list<array{key: string, value: string, children: list<mixed>}>}>
     */
    private function buildMailboxNotes(array $mailboxCounts): array
    {
        ksort($mailboxCounts, SORT_STRING);
        $children = [];
        foreach ($mailboxCounts as $mailbox => $count) {
            $children[] = [
                'key' => (string) $mailbox,
                'value' => (string) $count,
                'children' => [],
            ];
        }

        return [
            [
                'key' => 'Ящики',
                'value' => implode(', ', array_map('strval', array_keys($mailboxCounts))),
                'children' => $children,
            ],
        ];
    }

    /**
     * @return array{total: int, branches: array<string, int>}
     */
    private function emptyWeekBucket(): array
    {
        $branches = [];
        foreach (self::BRANCH_SLUGS as $slug) {
            $branches[$slug] = 0;
        }

        return ['total' => 0, 'branches' => $branches];
    }

    /**
     * Потоково загружает страницы письменных обращений из don_snab (с запасом ±1 день)
     * и агрегирует в счётчики по неделям, филиалам и городам.
     *
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     counts: array<string, array{total: int, branches: array<string, int>}>,
     *     cityCounts: array<string, array<string, int>>,
     *     unknown: array<string, list<int>>
     * }|JsonResponse
     */
    private function fetchAndAggregatePublicRequests(array $weeks, \DateTimeZone $tz): array|JsonResponse
    {
        @set_time_limit(120);

        $emptyCityTemplate = [];
        foreach (array_keys(self::CITY_TO_BRANCH_MAP) as $citySlug) {
            $emptyCityTemplate[$citySlug] = 0;
        }

        $counts = [];
        $cityCounts = [];
        foreach ($weeks as $monday) {
            $key = $monday->format('Y-m-d');
            $counts[$key] = $this->emptyWeekBucket();
            $cityCounts[$key] = $emptyCityTemplate;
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
                                'Превышен лимит пагинации обращений (%d страниц). Уменьшите диапазон дат.',
                                self::MAX_PAGES,
                            ),
                        ],
                        Response::HTTP_BAD_GATEWAY,
                    );
                }

                $list = $this->citizenAppealApi->getList([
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

                foreach ($list->items as $appeal) {
                    if (isset($seenIds[$appeal->id])) {
                        continue;
                    }
                    $seenIds[$appeal->id] = true;

                    $createdLocal = $appeal->createdAt->setTimezone($tz);
                    $weekKey = $this->isoWeekMonday($createdLocal, $tz)->format('Y-m-d');
                    if (!isset($counts[$weekKey])) {
                        continue;
                    }

                    ++$counts[$weekKey]['total'];

                    $normalizedCity = mb_strtolower(trim($appeal->city), 'UTF-8');
                    $branchSlug = self::CITY_TO_BRANCH_MAP[$normalizedCity] ?? null;
                    if ($branchSlug !== null) {
                        ++$counts[$weekKey]['branches'][$branchSlug];
                        ++$cityCounts[$weekKey][$normalizedCity];
                    } else {
                        $label = trim($appeal->city) !== '' ? trim($appeal->city) : '<пусто>';
                        $unknown[$label][] = $appeal->id;
                    }
                }

                $totalPages = max(1, $list->pages);
                ++$page;
            } while ($page <= $totalPages);
        } catch (\Throwable $e) {
            return $this->json(
                ['error' => 'Ошибка загрузки обращений из don_snab: ' . $e->getMessage()],
                Response::HTTP_BAD_GATEWAY,
            );
        }

        return [
            'counts' => $counts,
            'cityCounts' => $cityCounts,
            'unknown' => $unknown,
        ];
    }

    /**
     * Потоково загружает голосовые сообщения через шлюз external_api_service (с запасом ±1 день)
     * и за один проход агрегирует все сообщения + необработанные (status === 'new').
     *
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     allCounts: array<string, array{total: int, branches: array<string, int>}>,
     *     allMailboxes: array<string, array<string, array<string, int>>>,
     *     unprocessedCounts: array<string, array{total: int, branches: array<string, int>}>,
     *     unprocessedMailboxes: array<string, array<string, array<string, int>>>,
     *     unknown: array<string, list<int>>
     * }|JsonResponse
     */
    private function fetchAndAggregateVoicemail(array $weeks, \DateTimeZone $tz, ?string $authorization): array|JsonResponse
    {
        @set_time_limit(120);

        $authHeader = trim((string) $authorization);
        if ($authHeader === '') {
            return $this->json(
                ['error' => 'Отсутствует заголовок Authorization для запроса к шлюзу external_api_service.'],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $baseUrl = rtrim(trim((string) $this->externalApiUrl), '/');
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_EXTERNAL_API_URL;
        }

        $allCounts = [];
        $allMailboxes = [];
        $unprocessedCounts = [];
        $unprocessedMailboxes = [];
        foreach ($weeks as $monday) {
            $key = $monday->format('Y-m-d');
            $allCounts[$key] = $this->emptyWeekBucket();
            $allMailboxes[$key] = [];
            $unprocessedCounts[$key] = $this->emptyWeekBucket();
            $unprocessedMailboxes[$key] = [];
        }

        $firstMonday = $weeks[0];
        $lastSunday = $weeks[array_key_last($weeks)]->modify('+6 days');
        $fetchFrom = $firstMonday->modify('-1 day')->format('Y-m-d');
        $fetchTo = $lastSunday->modify('+1 day')->format('Y-m-d');

        /** @var array<int, true> $seenIds */
        $seenIds = [];
        $unknown = [];
        $page = 1;

        do {
            if ($page > self::MAX_PAGES) {
                return $this->json(
                    [
                        'error' => sprintf(
                            'Превышен лимит пагинации голосовой почты (%d страниц). Уменьшите диапазон дат.',
                            self::MAX_PAGES,
                        ),
                    ],
                    Response::HTTP_BAD_GATEWAY,
                );
            }

            try {
                $response = $this->httpClient->request('GET', $baseUrl . self::VOICEMAIL_MESSAGES_PATH, [
                    'headers' => [
                        'Accept' => 'application/json',
                        'Authorization' => $authHeader,
                    ],
                    'query' => [
                        'page' => $page,
                        'limit' => self::API_PAGE_LIMIT,
                        'dateFrom' => $fetchFrom,
                        'dateTo' => $fetchTo,
                    ],
                    'timeout' => 30,
                    'max_duration' => 60,
                ]);
                $statusCode = $response->getStatusCode();
                $rawContent = $response->getContent(false);
            } catch (ExceptionInterface $e) {
                return $this->json(
                    ['error' => 'Не удалось подключиться к сервису голосовой почты через external_api_service: ' . $e->getMessage()],
                    Response::HTTP_BAD_GATEWAY,
                );
            }

            $decoded = json_decode($rawContent, true);
            if ($statusCode < 200 || $statusCode >= 300) {
                $remoteError = \is_array($decoded) && isset($decoded['error']) && \is_string($decoded['error'])
                    ? trim($decoded['error'])
                    : '';
                $message = $remoteError !== ''
                    ? sprintf('Ошибка сервиса голосовой почты (voicemail_service, код %d): %s', $statusCode, $remoteError)
                    : sprintf('Сервис голосовой почты (voicemail_service) вернул ошибку (код %d).', $statusCode);
                $outStatus = match ($statusCode) {
                    400, 401, 403, 503 => $statusCode,
                    default => Response::HTTP_BAD_GATEWAY,
                };

                return $this->json(['error' => $message], $outStatus);
            }

            if (!\is_array($decoded) || !\is_array($decoded['items'] ?? null)) {
                return $this->json(
                    ['error' => 'Сервис голосовой почты (voicemail_service) вернул некорректный ответ.'],
                    Response::HTTP_BAD_GATEWAY,
                );
            }

            $items = $decoded['items'];
            if ($items === []) {
                break;
            }

            foreach ($items as $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $id = (int) ($item['id'] ?? 0);
                if ($id <= 0 || isset($seenIds[$id])) {
                    continue;
                }
                $seenIds[$id] = true;

                $rawReceivedAt = (string) ($item['receivedAt'] ?? '');
                if ($rawReceivedAt === '') {
                    continue;
                }
                try {
                    $receivedLocal = (new \DateTimeImmutable($rawReceivedAt))->setTimezone($tz);
                } catch (\Throwable) {
                    continue;
                }

                $weekKey = $this->isoWeekMonday($receivedLocal, $tz)->format('Y-m-d');
                if (!isset($allCounts[$weekKey])) {
                    continue;
                }

                $mailbox = trim((string) ($item['mailbox'] ?? ''));
                if (isset(self::SKIP_VOICEMAIL_MAILBOXES[$mailbox])) {
                    continue;
                }

                $isUnprocessed = ((string) ($item['status'] ?? '')) === 'new';

                ++$allCounts[$weekKey]['total'];
                if ($isUnprocessed) {
                    ++$unprocessedCounts[$weekKey]['total'];
                }

                $branchSlug = $this->resolveVoicemailBranchSlug($mailbox);
                if ($branchSlug !== null) {
                    ++$allCounts[$weekKey]['branches'][$branchSlug];
                    $allMailboxes[$weekKey][$branchSlug][$mailbox] = ($allMailboxes[$weekKey][$branchSlug][$mailbox] ?? 0) + 1;

                    if ($isUnprocessed) {
                        ++$unprocessedCounts[$weekKey]['branches'][$branchSlug];
                        $unprocessedMailboxes[$weekKey][$branchSlug][$mailbox] = ($unprocessedMailboxes[$weekKey][$branchSlug][$mailbox] ?? 0) + 1;
                    }
                } else {
                    $label = $mailbox !== '' ? $mailbox : '<пусто>';
                    $unknown[$label][] = $id;
                }
            }

            $totalPages = max(1, (int) ($decoded['pagination']['pages'] ?? 1));
            ++$page;
        } while ($page <= $totalPages);

        return [
            'allCounts' => $allCounts,
            'allMailboxes' => $allMailboxes,
            'unprocessedCounts' => $unprocessedCounts,
            'unprocessedMailboxes' => $unprocessedMailboxes,
            'unknown' => $unknown,
        ];
    }

    private function resolveVoicemailBranchSlug(string $mailbox): ?string
    {
        if ($mailbox === '' || !ctype_digit($mailbox)) {
            return null;
        }

        return match (intdiv((int) $mailbox, 100)) {
            1       => 'donetsk',
            2, 8    => 'makeevka',
            3, 7    => 'shakhtersk',
            4       => 'mariupol',
            5       => 'enakievo',
            6       => 'gorlovka',
            default => null,
        };
    }

    /**
     * Загружает статистику звонков из FreePBX через external_api_service понедельно (с кэшем)
     * и раскладывает на «Всего звонков» (total.count) и «Неотвечено звонков» (noAnswer.count).
     *
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     totalCounts: array<string, array{total: int, branches: array<string, int>}>,
     *     totalExtCounts: array<string, array<string, int>>,
     *     unansweredCounts: array<string, array{total: int, branches: array<string, int>}>,
     *     unansweredExtCounts: array<string, array<string, int>>
     * }|JsonResponse
     */
    private function fetchAndAggregateCalls(array $weeks, ?string $authorization): array|JsonResponse
    {
        @set_time_limit(180);

        $authHeader = trim((string) $authorization);
        if ($authHeader === '') {
            return $this->json(
                ['error' => 'Отсутствует заголовок Authorization для запроса к шлюзу external_api_service.'],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $baseUrl = rtrim(trim((string) $this->externalApiUrl), '/');
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_EXTERNAL_API_URL;
        }

        $totalCounts = [];
        $totalExtCounts = [];
        $unansweredCounts = [];
        $unansweredExtCounts = [];

        foreach ($weeks as $monday) {
            $weekKey = $monday->format('Y-m-d');
            $sundayKey = $monday->modify('+6 days')->format('Y-m-d');

            try {
                $response = $this->httpClient->request('GET', $baseUrl . self::FREEPBX_REPORT_PATH, [
                    'headers' => [
                        'Accept' => 'application/json',
                        'Authorization' => $authHeader,
                    ],
                    'query' => [
                        'dateFrom' => $weekKey,
                        'dateTo' => $sundayKey,
                        'numbers' => self::FREEPBX_REQUEST_NUMBERS,
                    ],
                    'timeout' => 95,
                    'max_duration' => 100,
                ]);
                $statusCode = $response->getStatusCode();
                $rawContent = $response->getContent(false);
            } catch (ExceptionInterface $e) {
                return $this->json(
                    ['error' => 'Не удалось подключиться к сервису статистики звонков (FreePBX) через external_api_service: ' . $e->getMessage()],
                    Response::HTTP_BAD_GATEWAY,
                );
            }

            $decoded = json_decode($rawContent, true);
            if ($statusCode < 200 || $statusCode >= 300) {
                $remoteError = \is_array($decoded) && isset($decoded['error']) && \is_string($decoded['error'])
                    ? trim($decoded['error'])
                    : '';
                $message = $remoteError !== ''
                    ? sprintf('Ошибка сервиса звонков (FreePBX, код %d): %s', $statusCode, $remoteError)
                    : sprintf('Сервис звонков (FreePBX) вернул ошибку (код %d).', $statusCode);
                $outStatus = match ($statusCode) {
                    400, 401, 403, 503, 504 => $statusCode,
                    default => Response::HTTP_BAD_GATEWAY,
                };

                return $this->json(['error' => $message], $outStatus);
            }

            if (!\is_array($decoded) || !\is_array($decoded['departments'] ?? null)) {
                return $this->json(
                    ['error' => 'Сервис звонков (FreePBX) вернул некорректный ответ.'],
                    Response::HTTP_BAD_GATEWAY,
                );
            }

            $deptByCode = [];
            foreach ($decoded['departments'] as $dept) {
                if (!\is_array($dept)) {
                    continue;
                }
                $code = trim((string) ($dept['code'] ?? ''));
                if ($code !== '') {
                    $deptByCode[$code] = $dept;
                }
            }

            $weekTotalBranches = [];
            $weekUnansweredBranches = [];
            $weekTotalSum = 0;
            $weekUnansweredSum = 0;
            $weekTotalExt = [];
            $weekUnansweredExt = [];

            foreach (self::CALL_NUMBERS_BY_BRANCH as $slug => $codes) {
                $branchTotal = 0;
                $branchUnanswered = 0;
                foreach ($codes as $code) {
                    $dept = $deptByCode[$code] ?? null;
                    $cntTotal = \is_array($dept) ? (int) ($dept['total']['count'] ?? 0) : 0;
                    $cntNoAnswer = \is_array($dept) ? (int) ($dept['noAnswer']['count'] ?? 0) : 0;

                    $branchTotal += $cntTotal;
                    $branchUnanswered += $cntNoAnswer;
                    $weekTotalExt[$code] = $cntTotal;
                    $weekUnansweredExt[$code] = $cntNoAnswer;
                }

                $weekTotalBranches[$slug] = $branchTotal;
                $weekUnansweredBranches[$slug] = $branchUnanswered;
                $weekTotalSum += $branchTotal;
                $weekUnansweredSum += $branchUnanswered;
            }

            $totalCounts[$weekKey] = [
                'total' => $weekTotalSum,
                'branches' => $weekTotalBranches,
            ];
            $totalExtCounts[$weekKey] = $weekTotalExt;
            $unansweredCounts[$weekKey] = [
                'total' => $weekUnansweredSum,
                'branches' => $weekUnansweredBranches,
            ];
            $unansweredExtCounts[$weekKey] = $weekUnansweredExt;
        }

        return [
            'totalCounts' => $totalCounts,
            'totalExtCounts' => $totalExtCounts,
            'unansweredCounts' => $unansweredCounts,
            'unansweredExtCounts' => $unansweredExtCounts,
        ];
    }
}
