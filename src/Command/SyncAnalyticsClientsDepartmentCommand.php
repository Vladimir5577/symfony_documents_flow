<?php

declare(strict_types=1);

namespace App\Command;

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
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:analytics:sync-clients-department',
    description: 'Формирует еженедельные отчёты аналитики «Абонентский отдел» по заявкам на договор из don_snab.',
)]
final class SyncAnalyticsClientsDepartmentCommand extends Command
{
    private const REPORT_TIMEZONE = 'Europe/Moscow';
    private const API_PAGE_LIMIT = 100;
    private const MAX_WEEKS = 104;
    private const MAX_PAGES = 500;
    private const LOCK_FILENAME = 'app_analytics_sync_clients_department.lock';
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

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsBoardRepository $boardRepository,
        private readonly AnalyticsPeriodRepository $periodRepository,
        private readonly AnalyticsReportRepository $reportRepository,
        private readonly UserRepository $userRepository,
        private readonly ContractApplicationApiService $contractApplicationApi,
        private readonly FillReportValueService $fillReportValueService,
        private readonly ApproveReportService $approveReportService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'date',
                InputArgument::OPTIONAL,
                'Любая дата внутри нужной недели (YYYY-MM-DD). Без аргумента — прошлая завершённая неделя.',
            )
            ->addOption(
                'to',
                null,
                InputOption::VALUE_REQUIRED,
                'Конечная дата диапазона недель (YYYY-MM-DD) для пакетного формирования отчётов (макс. 104 недели).',
            )
            ->addOption(
                'user-id',
                null,
                InputOption::VALUE_REQUIRED,
                'ID пользователя для created_by / approved_by (по умолчанию первый активный ROLE_ADMIN).',
            )
            ->addOption(
                'draft',
                null,
                InputOption::VALUE_NONE,
                'Сохранять отчёты в статусе draft вместо confirmed.',
            )
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Перезаписывать значения, если отчёт за эту неделю уже существует.',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Только посчитать и показать результат, ничего не записывая в БД.',
            )
            ->addOption(
                'allow-root',
                null,
                InputOption::VALUE_NONE,
                'Разрешить запуск от root (не рекомендуется: ломает права на var/cache для php-fpm).',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (
            \function_exists('posix_geteuid')
            && posix_geteuid() === 0
            && !(bool) $input->getOption('allow-root')
        ) {
            $io->error(
                'Команда запущена от root — это может сломать права на var/cache и var/log для php-fpm (500 на сайте). '
                . 'Запускайте от www-data (например: docker exec -u www-data php_container php bin/console ...).',
            );

            return Command::FAILURE;
        }

        $lockHandle = $this->acquireLock();
        if ($lockHandle === null) {
            $io->warning('Другой экземпляр app:analytics:sync-clients-department уже выполняется — запуск пропущен.');

            return Command::SUCCESS;
        }

        try {
            return $this->runSync($input, $io);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function runSync(InputInterface $input, SymfonyStyle $io): int
    {
        $tz = new \DateTimeZone(self::REPORT_TIMEZONE);

        try {
            $weeks = $this->resolveTargetWeeks(
                $input->getArgument('date'),
                $input->getOption('to'),
                $tz,
            );
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $board = $this->boardRepository->findOneBy(['category' => AnalyticsCategory::ClientsDepartment]);
        if (!$board instanceof AnalyticsBoard) {
            $io->error('Доска с категорией clients_department не найдена в analytics_boards.');

            return Command::FAILURE;
        }
        if ($board->getPeriodType() !== AnalyticsPeriodType::Weekly) {
            $io->error(sprintf('Доска #%d имеет тип периода %s, ожидается weekly.', $board->getId(), $board->getPeriodType()->value));

            return Command::FAILURE;
        }

        $activeVersion = $board->getActiveVersion();
        if (!$activeVersion instanceof AnalyticsBoardVersion) {
            $io->error(sprintf('У доски «%s» (#%d) нет активной версии.', $board->getName(), $board->getId()));

            return Command::FAILURE;
        }

        $activeMetricMap = $this->indexVersionMetrics($activeVersion);
        if (!isset($activeMetricMap[self::ROOT_METRIC_KEY])) {
            $io->error(sprintf(
                'В активной версии доски (v%d) отсутствует корневая метрика %s.',
                $activeVersion->getVersionNumber(),
                self::ROOT_METRIC_KEY,
            ));

            return Command::FAILURE;
        }

        $missingChildKeys = array_values(array_diff(
            array_values(self::ORGANIZATION_METRIC_MAP),
            array_keys($activeMetricMap),
        ));
        if ($missingChildKeys !== []) {
            $io->warning(sprintf(
                'В активной версии доски (v%d) отсутствуют дочерние метрики: %s. Они будут пропущены.',
                $activeVersion->getVersionNumber(),
                implode(', ', $missingChildKeys),
            ));
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $asDraft = (bool) $input->getOption('draft');
        $force = (bool) $input->getOption('force');

        $author = $this->resolveAuthor($input->getOption('user-id'));
        if (!$author instanceof User) {
            $io->error('Не удалось определить пользователя для created_by. Передайте корректный --user-id.');

            return Command::FAILURE;
        }

        $firstMonday = $weeks[0];
        $lastSunday = $weeks[array_key_last($weeks)]->modify('+6 days');

        $io->writeln(sprintf(
            'Доска: %s (#%d, v%d) | Автор: #%d (%s) | Недель: %d (%s — %s)%s',
            $board->getName(),
            $board->getId(),
            $activeVersion->getVersionNumber(),
            $author->getId(),
            $author->getLogin() ?? '',
            \count($weeks),
            $firstMonday->format('Y-m-d'),
            $lastSunday->format('Y-m-d'),
            $dryRun ? ' | DRY-RUN' : '',
        ));

        try {
            ['counts' => $countsByWeek, 'unknown' => $unknownOrganizations] = $this->fetchAndAggregateByWeek(
                $firstMonday,
                $lastSunday,
                $weeks,
                $tz,
            );
        } catch (\Throwable $e) {
            $io->error('Ошибка загрузки заявок из don_snab: ' . $e->getMessage());

            return Command::FAILURE;
        }

        if ($unknownOrganizations !== []) {
            $lines = [];
            foreach ($unknownOrganizations as $org => $ids) {
                $lines[] = sprintf('«%s» (заявки: #%s)', $org, implode(', #', $ids));
            }
            $io->warning("Обнаружены неизвестные значения organization (учтены в итоге, но не попали в филиалы):\n - " . implode("\n - ", $lines));
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $tableRows = [];

        try {
            foreach ($weeks as $monday) {
                $weekKey = $monday->format('Y-m-d');
                $sunday = $monday->modify('+6 days');
                $weekCounts = $countsByWeek[$weekKey];

                $action = $dryRun ? 'dry-run' : $this->saveWeekReport(
                    $board,
                    $activeVersion,
                    $monday,
                    $weekCounts,
                    $author,
                    $asDraft,
                    $force,
                );

                match ($action) {
                    'created' => ++$created,
                    'updated' => ++$updated,
                    'skipped' => ++$skipped,
                    default   => null,
                };

                $tableRows[] = [
                    sprintf('%s — %s', $weekKey, $sunday->format('Y-m-d')),
                    $weekCounts[self::ROOT_METRIC_KEY],
                    $weekCounts['clients_department_contract_applications_apply_count_head_office'],
                    $weekCounts['clients_department_contract_applications_apply_count_donetsk'],
                    $weekCounts['clients_department_contract_applications_apply_count_makeevka'],
                    $weekCounts['clients_department_contract_applications_apply_count_mariupol'],
                    $weekCounts['clients_department_contract_applications_apply_count_shakhtersk'],
                    $weekCounts['clients_department_contract_applications_apply_count_gorlovka'],
                    $weekCounts['clients_department_contract_applications_apply_count_enakievo'],
                    $action,
                ];
            }
        } catch (\Throwable $e) {
            if ($tableRows !== []) {
                $io->table(
                    ['Неделя', 'Всего', 'Головная', 'Донецк', 'Макеевка', 'Мариуполь', 'Шахтёрск', 'Горловка', 'Енакиево', 'Результат'],
                    $tableRows,
                );
            }
            $io->error('Ошибка записи отчёта в БД: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->table(
            ['Неделя', 'Всего', 'Головная', 'Донецк', 'Макеевка', 'Мариуполь', 'Шахтёрск', 'Горловка', 'Енакиево', 'Результат'],
            $tableRows,
        );

        if ($dryRun) {
            $io->note('Режим --dry-run: изменения в БД не записывались.');

            return Command::SUCCESS;
        }

        $io->success(sprintf(
            'Готово. Создано: %d, обновлено: %d, пропущено: %d.',
            $created,
            $updated,
            $skipped,
        ));

        return Command::SUCCESS;
    }

    /**
     * Неблокирующая файловая блокировка: защищает от параллельного наложения запусков крона.
     *
     * @return resource|null
     */
    private function acquireLock()
    {
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::LOCK_FILENAME;
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Не удалось открыть lock-файл %s.', $path));
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * @return list<\DateTimeImmutable> Понедельники (00:00:00 Europe/Moscow) всех целевых ISO-недель.
     */
    private function resolveTargetWeeks(mixed $rawDate, mixed $rawTo, \DateTimeZone $tz): array
    {
        $now = new \DateTimeImmutable('now', $tz);
        $currentMonday = $this->isoWeekMonday($now, $tz);

        if ($rawDate === null || $rawDate === '') {
            if ($rawTo !== null && $rawTo !== '') {
                throw new \InvalidArgumentException('Опция --to требует указания начальной даты (аргумент date).');
            }

            return [$this->isoWeekMonday($now->modify('-7 days'), $tz)];
        }

        $fromDate = $this->parseDate((string) $rawDate, 'date', $tz);
        $startMonday = $this->isoWeekMonday($fromDate, $tz);

        $endMonday = $startMonday;
        if ($rawTo !== null && $rawTo !== '') {
            $toDate = $this->parseDate((string) $rawTo, '--to', $tz);
            $endMonday = $this->isoWeekMonday($toDate, $tz);
            if ($endMonday < $startMonday) {
                throw new \InvalidArgumentException('Дата --to не может быть раньше начальной даты.');
            }
        }

        if ($endMonday > $currentMonday) {
            throw new \InvalidArgumentException(sprintf(
                'Нельзя формировать отчёт за будущую неделю (%s > текущая %s).',
                $endMonday->format('Y-m-d'),
                $currentMonday->format('Y-m-d'),
            ));
        }

        $weeks = [];
        for ($cursor = $startMonday; $cursor <= $endMonday; $cursor = $cursor->modify('+7 days')) {
            $weeks[] = $cursor;
            if (\count($weeks) > self::MAX_WEEKS) {
                throw new \InvalidArgumentException(sprintf(
                    'Слишком большой диапазон (более %d недель за один запуск). Разбейте выгрузку на несколько интервалов.',
                    self::MAX_WEEKS,
                ));
            }
        }

        return $weeks;
    }

    private function parseDate(string $raw, string $label, \DateTimeZone $tz): \DateTimeImmutable
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $raw) {
            throw new \InvalidArgumentException(sprintf('Неверный формат %s: «%s». Ожидается YYYY-MM-DD.', $label, $raw));
        }

        return $dt;
    }

    private function isoWeekMonday(\DateTimeImmutable $date, \DateTimeZone $tz): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', $tz))
            ->setISODate((int) $date->format('o'), (int) $date->format('W'))
            ->setTime(0, 0, 0);
    }

    /**
     * Потоково загружает страницы заявок из don_snab (с запасом ±1 день на границы таймзон)
     * и сразу агрегирует в счётчики по неделям, не накапливая DTO в памяти.
     *
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return array{
     *     counts: array<string, array<string, int>>,
     *     unknown: array<string, list<int>>
     * }
     */
    private function fetchAndAggregateByWeek(
        \DateTimeImmutable $firstMonday,
        \DateTimeImmutable $lastSunday,
        array $weeks,
        \DateTimeZone $tz,
    ): array {
        $emptyTemplate = [self::ROOT_METRIC_KEY => 0];
        foreach (self::ORGANIZATION_METRIC_MAP as $metricKey) {
            $emptyTemplate[$metricKey] = 0;
        }

        $counts = [];
        foreach ($weeks as $monday) {
            $counts[$monday->format('Y-m-d')] = $emptyTemplate;
        }

        $fetchFrom = $firstMonday->modify('-1 day')->format('Y-m-d');
        $fetchTo = $lastSunday->modify('+1 day')->format('Y-m-d');

        /** @var array<int, true> $seenIds */
        $seenIds = [];
        $unknown = [];
        $page = 1;

        do {
            if ($page > self::MAX_PAGES) {
                throw new \RuntimeException(sprintf(
                    'Превышен лимит пагинации (%d страниц). Запись прервана, чтобы не сохранить неполные данные.',
                    self::MAX_PAGES,
                ));
            }

            $list = $this->contractApplicationApi->getList([
                'page'     => $page,
                'limit'    => self::API_PAGE_LIMIT,
                'dateFrom' => $fetchFrom,
                'dateTo'   => $fetchTo,
                'sort'     => 'id',
                'order'    => 'asc',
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
     * @param array<string, int> $weekCounts
     *
     * @return 'created'|'updated'|'skipped'
     */
    private function saveWeekReport(
        AnalyticsBoard $board,
        AnalyticsBoardVersion $activeVersion,
        \DateTimeImmutable $monday,
        array $weekCounts,
        User $author,
        bool $asDraft,
        bool $force,
    ): string {
        $period = $this->getOrCreateWeeklyPeriod($monday);
        $existing = $this->reportRepository->findOneBy([
            'board'  => $board,
            'period' => $period,
        ]);

        if ($existing instanceof AnalyticsReport && !$force) {
            return 'skipped';
        }

        try {
            return $this->em->wrapInTransaction(function () use (
                $existing,
                $activeVersion,
                $period,
                $weekCounts,
                $author,
                $asDraft,
            ): string {
                if ($existing instanceof AnalyticsReport) {
                    $report = $existing;
                    $version = $report->getBoardVersion() ?? $activeVersion;
                    $values = $this->buildValuesPayload($version, $weekCounts);
                    $existingNotes = $this->extractExistingNotes($report, array_keys($values));

                    if ($asDraft) {
                        $report->setStatus(AnalyticsReportStatus::Draft);
                        $report->setApprovedBy(null);
                        $report->setApprovedAt(null);
                    }

                    $this->fillReportValueService->fillValues(
                        $report,
                        $values,
                        $author,
                        forceEdit: true,
                        notes: $existingNotes,
                    );

                    if (!$asDraft) {
                        if ($report->getStatus() === AnalyticsReportStatus::Draft) {
                            $this->approveReportService->confirm($report, $author);
                        } else {
                            $report->setApprovedBy($author);
                            $report->setApprovedAt(new \DateTimeImmutable());
                            $this->em->flush();
                        }
                    }

                    return 'updated';
                }

                $report = new AnalyticsReport();
                $report->setBoardVersion($activeVersion);
                $report->setPeriod($period);
                $report->setCreatedBy($author);

                $this->em->persist($report);
                $this->em->flush();

                $values = $this->buildValuesPayload($activeVersion, $weekCounts);
                $this->fillReportValueService->fillValues($report, $values, $author);

                if (!$asDraft) {
                    $this->approveReportService->confirm($report, $author);
                }

                return 'created';
            });
        } catch (UniqueConstraintViolationException) {
            if (!$force) {
                return 'skipped';
            }

            throw new \RuntimeException(sprintf(
                'Конфликт уникальности: отчёт за неделю %s был создан параллельно.',
                $monday->format('Y-m-d'),
            ));
        }
    }

    /**
     * Сохраняет существующие ручные пояснения (value_json) по обновляемым метрикам при --force.
     *
     * @param list<int> $targetVersionMetricIds
     *
     * @return array<int, array<int, mixed>>
     */
    private function extractExistingNotes(AnalyticsReport $report, array $targetVersionMetricIds): array
    {
        $allowed = array_flip($targetVersionMetricIds);
        $notes = [];

        foreach ($report->getValues() as $rv) {
            $vmId = $rv->getBoardVersionMetric()?->getId();
            $json = $rv->getValueJson();
            if ($vmId !== null && isset($allowed[$vmId]) && \is_array($json) && $json !== []) {
                $notes[$vmId] = $json;
            }
        }

        return $notes;
    }

    /**
     * @param array<string, int> $weekCounts
     *
     * @return array<int, string> [boardVersionMetricId => numericString]
     */
    private function buildValuesPayload(AnalyticsBoardVersion $version, array $weekCounts): array
    {
        $metricMap = $this->indexVersionMetrics($version);
        $values = [];

        foreach ($weekCounts as $businessKey => $count) {
            $vm = $metricMap[$businessKey] ?? null;
            if ($vm === null || $vm->getId() === null) {
                continue;
            }
            $values[$vm->getId()] = (string) $count;
        }

        return $values;
    }

    /**
     * @return array<string, AnalyticsBoardVersionMetric>
     */
    private function indexVersionMetrics(AnalyticsBoardVersion $version): array
    {
        $map = [];
        foreach ($version->getVersionMetrics() as $vm) {
            $businessKey = $vm->getMetric()?->getBusinessKey();
            if ($businessKey !== null && $businessKey !== '') {
                $map[$businessKey] = $vm;
            }
        }

        return $map;
    }

    private function getOrCreateWeeklyPeriod(\DateTimeImmutable $monday): AnalyticsPeriod
    {
        $periodDate = new \DateTimeImmutable($monday->format('Y-m-d'));
        $existing = $this->periodRepository->findOneBy([
            'type'      => AnalyticsPeriodType::Weekly,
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
                'type'      => $candidate->getType()->value,
                'startDate' => $candidate->getStartDate()->format('Y-m-d'),
                'endDate'   => $candidate->getEndDate()->format('Y-m-d'),
            ],
        );

        $period = $this->periodRepository->findOneBy([
            'type'      => AnalyticsPeriodType::Weekly,
            'startDate' => $periodDate,
        ]);
        if (!$period instanceof AnalyticsPeriod) {
            throw new \RuntimeException(sprintf('Не удалось создать или найти период за неделю %s.', $monday->format('Y-m-d')));
        }

        return $period;
    }

    private function resolveAuthor(mixed $rawUserId): ?User
    {
        if ($rawUserId !== null && $rawUserId !== '') {
            if (!ctype_digit((string) $rawUserId)) {
                return null;
            }

            return $this->userRepository->findActive((int) $rawUserId);
        }

        $admins = $this->userRepository->findByRoleName('ROLE_ADMIN');
        if ($admins === []) {
            return null;
        }

        usort($admins, static fn (User $a, User $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));

        return $admins[0];
    }
}
