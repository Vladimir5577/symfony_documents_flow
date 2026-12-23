<?php

declare(strict_types=1);

namespace App\Command\Onec;

use App\Entity\Organization\AbstractOrganization;
use App\Entity\Organization\Department;
use App\Entity\Organization\Organization;
use App\Entity\User\User;
use App\Enum\User\WorkerStatus;
use App\Service\Onec\OnecStaffSnapshotService;
use App\Service\User\LoginGeneratorService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Регулярная синхронизация организаций и пользователей с API 1С:ЗУП.
 *
 * Работает строго по GUID (organization.onec_guid и user.onec_person_id):
 *   1. Организации: обновляет названия/родителя у привязанных и создаёт новые активные
 *      филиалы/отделы. Ничего не удаляет, внешние организации («Сторонняя», «МИНСТРОЙ») не трогает.
 *   2. Пользователи:
 *      - для существующих (найдены по onec_person_id): обновляет ФИО, даты рождения/приёма/увольнения,
 *        табельный номер, onec_employee_id, должность и отдел (для активных). При повторном приёме
 *        очищает dismissal_date. Поле deleted_at и локальные поля (login, password, email, phone,
 *        boss, workerStatus, roles, workWithDocuments, avatarName) НЕ трогает.
 *      - для новых активных сотрудников из 1С (не archived, есть hireDate, нет dismissalDate):
 *        создаёт User через Doctrine (генерирует уникальный login, ставит стандартный пароль,
 *        WorkerStatus::AT_WORK, срабатывает UserSyncEntityListener -> RabbitMQ).
 *      - уже уволенных/архивных, которых никогда не было в портале, НЕ создаёт.
 *      - пользователей без onec_person_id (admin, support, Сторонняя и др.) НЕ трогает.
 *
 * Примеры запуска:
 *   php bin/console app:onec:sync-staff --dry-run
 *   php bin/console app:onec:sync-staff --fetch --dry-run
 *   php bin/console app:onec:sync-staff --fetch
 */
#[AsCommand(
    name: 'app:onec:sync-staff',
    description: 'Регулярная синхронизация организаций и пользователей из 1С:ЗУП (по onec_guid и onec_person_id)',
)]
final class SyncOnecStaffCommand extends Command
{
    /**
     * Стандартный предхэшированный пароль для новых импортируемых пользователей
     * (такой же, как в ImportWorkersFromExcelCommand).
     */
    private const string DEFAULT_PASSWORD_HASH = '$2y$13$QG.67c6h2u0y2e0YyRaWHOqZVgGAoLo0jOix4TaJLckj36PaQaQVO';

    private const int FLUSH_BATCH_SIZE = 100;

    public function __construct(
        private readonly OnecStaffSnapshotService $snapshotService,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoginGeneratorService $loginGenerator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('fetch', null, InputOption::VALUE_NONE, 'Перед синхронизацией скачать свежий снимок из API 1С')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Путь к JSON-файлу выгрузки 1С (по умолчанию var/onec_staff/latest.json)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только показать отчёт, ничего не сохранять в БД')
            ->addOption('no-create-users', null, InputOption::VALUE_NONE, 'Только обновлять существующих привязанных пользователей, не создавать новых')
            ->addOption('skip-orgs', null, InputOption::VALUE_NONE, 'Пропустить синхронизацию организаций и отделов');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $shouldFetch = (bool) $input->getOption('fetch');
        $fileOption = $input->getOption('file');
        $dryRun = (bool) $input->getOption('dry-run');
        $noCreateUsers = (bool) $input->getOption('no-create-users');
        $skipOrgs = (bool) $input->getOption('skip-orgs');

        try {
            if ($shouldFetch) {
                $io->text('Скачиваю свежую выгрузку из API 1С...');
                $fetched = $this->snapshotService->fetchAndSave();
                $io->info(sprintf(
                    'Снимок обновлён: %d записей (дата выгрузки %s, %.2f МБ) -> %s',
                    $fetched['count'],
                    $fetched['date'] ?: 'не указана',
                    $fetched['sizeBytes'] / 1024 / 1024,
                    $fetched['latestPath'],
                ));
            }

            $snapshot = $this->snapshotService->loadSnapshot(is_string($fileOption) ? $fileOption : null);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title('Синхронизация организаций и пользователей из 1С:ЗУП');
        $io->text(sprintf(
            'Источник: %s (дата выгрузки: %s, записей в файле: %d)',
            $snapshot['path'],
            $snapshot['date'] ?: 'не указана',
            $snapshot['count'],
        ));

        if ($dryRun) {
            $io->note('Режим --dry-run: изменения в БД НЕ будут сохранены (события в RabbitMQ не отправятся).');
        }
        if ($noCreateUsers) {
            $io->note('Режим --no-create-users: новые сотрудники создаваться не будут.');
        }

        $filters = $this->entityManager->getFilters();
        $softDeleteWasEnabled = $filters->isEnabled('softdeleteable');
        if ($softDeleteWasEnabled) {
            $filters->disable('softdeleteable');
        }

        try {
            $now = new \DateTimeImmutable();

            // 1. Синхронизация организаций по onec_guid
            $orgResult = $this->syncOrganizations($snapshot['employees'], $now, $dryRun, $skipOrgs);
            /** @var array<string, AbstractOrganization> $orgByGuid */
            $orgByGuid = $orgResult['orgByGuid'];

            if (!$dryRun && !$skipOrgs) {
                $this->entityManager->flush();
            }

            // 2. Синхронизация пользователей по onec_person_id
            $userResult = $this->syncUsers($snapshot['employees'], $orgByGuid, $now, $dryRun, $noCreateUsers);

            // 3. Вывод отчёта
            if (!$skipOrgs) {
                $io->section('Организации и отделы');
                $io->definitionList(
                    ['Филиалы — создано новых' => $orgResult['stats']['branches_created']],
                    ['Филиалы — обновлён full_name' => $orgResult['stats']['branches_updated']],
                    ['Отделы — создано новых' => $orgResult['stats']['depts_created']],
                    ['Отделы — обновлено (название/филиал)' => $orgResult['stats']['depts_updated']],
                );

                if ($orgResult['details'] !== []) {
                    $io->table(['Тип', 'Действие', 'Название / детали', '1С GUID'], array_slice($orgResult['details'], 0, 30));
                }
            }

            $io->section('Пользователи');
            $io->definitionList(
                ['Уникальных физлиц в выгрузке 1С (с датой приёма)' => $userResult['stats']['onec_persons_total']],
                ['Существующих пользователей — без изменений' => $userResult['stats']['users_unchanged']],
                ['Существующих пользователей — обновлено' => $userResult['stats']['users_updated']],
                ['  • из них уволено (поставлен dismissal_date)' => $userResult['stats']['users_newly_dismissed']],
                ['  • из них вернулось (снят dismissal_date)' => $userResult['stats']['users_rehired']],
                ['  • из них сменило ФИО (уйдёт в RabbitMQ)' => $userResult['stats']['users_fio_changed']],
                ['Новых активных сотрудников — создано' => $userResult['stats']['users_created']],
                ['Новых сотрудников — пропущено (без отдела/филиала в 1С)' => $userResult['stats']['users_skipped_no_org']],
                ['Новых сотрудников — пропущено (--no-create-users)' => $userResult['stats']['users_skipped_no_create']],
                ['Уволенных/архивных вне портала — пропущено' => $userResult['stats']['users_skipped_inactive']],
                ['Удалённых (soft-deleted) в БД — пропущено' => $userResult['stats']['users_skipped_deleted']],
            );

            $showLimit = $output->isVerbose() ? PHP_INT_MAX : 25;

            if ($userResult['updatedDetails'] !== []) {
                $totalUpd = count($userResult['updatedDetails']);
                $io->section(sprintf(
                    'Обновлённые пользователи (%d%s)',
                    $totalUpd,
                    $totalUpd > $showLimit ? ", показаны первые {$showLimit}; все: -v" : ''
                ));
                $io->table(['БД ID', 'ФИО', 'Изменения'], array_slice($userResult['updatedDetails'], 0, $showLimit));
            }

            if ($userResult['createdDetails'] !== []) {
                $totalNew = count($userResult['createdDetails']);
                $io->section(sprintf(
                    'Новые активные сотрудники из 1С (%d%s)',
                    $totalNew,
                    $totalNew > $showLimit ? ", показаны первые {$showLimit}; все: -v" : ''
                ));
                $io->table(['Логин', 'ФИО', 'Отдел', 'Должность', 'Таб. №'], array_slice($userResult['createdDetails'], 0, $showLimit));
            }

            if ($dryRun) {
                $io->warning('DRY-RUN завершён. Изменения в БД НЕ сохранены.');
            } else {
                $io->success('Синхронизация с 1С:ЗУП успешно завершена.');
            }

            return Command::SUCCESS;
        } finally {
            if ($softDeleteWasEnabled && !$filters->isEnabled('softdeleteable')) {
                $filters->enable('softdeleteable');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $employees
     * @return array{
     *     orgByGuid: array<string, AbstractOrganization>,
     *     stats: array<string, int>,
     *     details: list<array{0: string, 1: string, 2: string, 3: string}>
     * }
     */
    private function syncOrganizations(array $employees, \DateTimeImmutable $now, bool $dryRun, bool $skipOrgs): array
    {
        /** @var list<AbstractOrganization> $allDbOrgs */
        $allDbOrgs = $this->entityManager->getRepository(AbstractOrganization::class)->findAll();

        /** @var array<string, AbstractOrganization> $orgByGuid */
        $orgByGuid = [];
        foreach ($allDbOrgs as $org) {
            $guid = $org->getOnecGuid();
            if ($guid !== null && $guid !== '') {
                $orgByGuid[strtolower($guid)] = $org;
            }
        }

        $stats = [
            'branches_created' => 0,
            'branches_updated' => 0,
            'depts_created' => 0,
            'depts_updated' => 0,
        ];
        $details = [];

        if ($skipOrgs) {
            return ['orgByGuid' => $orgByGuid, 'stats' => $stats, 'details' => $details];
        }

        // Собираем активные филиалы и отделы из выгрузки 1С
        $activeBranches = [];
        $activeDepts = [];
        foreach ($employees as $employee) {
            if (!OnecStaffSnapshotService::isActiveEmployee($employee)) {
                continue;
            }

            $branch = $employee['branch'] ?? null;
            if (!is_array($branch) || empty($branch['id']) || empty($branch['name'])) {
                continue;
            }
            $branchId = trim((string) $branch['id']);
            $branchKey = strtolower($branchId);
            $activeBranches[$branchKey] = [
                'id' => $branchId,
                'name' => trim((string) $branch['name']),
            ];

            $dept = $employee['department'] ?? null;
            if (is_array($dept) && !empty($dept['id']) && !empty($dept['name'])) {
                $deptId = trim((string) $dept['id']);
                $deptKey = strtolower($deptId);
                $activeDepts[$deptKey] = [
                    'id' => $deptId,
                    'name' => trim((string) $dept['name']),
                    'branchKey' => $branchKey,
                ];
            }
        }

        // 1. Филиалы (branch -> корневая Organization)
        foreach ($activeBranches as $branchKey => $branchInfo) {
            $existing = $orgByGuid[$branchKey] ?? null;
            if ($existing !== null) {
                if ($existing->getDeletedAt() !== null) {
                    continue;
                }
                if ($existing->getFullName() !== $branchInfo['name']) {
                    $oldName = (string) $existing->getFullName();
                    $existing->setFullName($branchInfo['name']);
                    $existing->setOnecSyncedAt($now);
                    $stats['branches_updated']++;
                    $details[] = ['Филиал', 'обновлён full_name', sprintf('%s -> %s', $oldName, $branchInfo['name']), $branchInfo['id']];
                }
                continue;
            }

            $newOrg = new Organization();
            $newOrg->setName($branchInfo['name']);
            $newOrg->setFullName($branchInfo['name']);
            $newOrg->setOnecGuid($branchInfo['id']);
            $newOrg->setOnecSyncedAt($now);

            if (!$dryRun) {
                $this->entityManager->persist($newOrg);
            }
            $orgByGuid[$branchKey] = $newOrg;
            $stats['branches_created']++;
            $details[] = ['Филиал', 'СОЗДАН', $branchInfo['name'], $branchInfo['id']];
        }

        // 2. Отделы (department -> Department под своим филиалом)
        foreach ($activeDepts as $deptKey => $deptInfo) {
            $parentOrg = $orgByGuid[$deptInfo['branchKey']] ?? null;
            if ($parentOrg === null || $parentOrg->getDeletedAt() !== null) {
                continue;
            }

            $existing = $orgByGuid[$deptKey] ?? null;
            if ($existing !== null) {
                if ($existing->getDeletedAt() !== null) {
                    continue;
                }
                $changes = [];
                if ($existing->getName() !== $deptInfo['name']) {
                    $changes[] = sprintf('название: %s -> %s', (string) $existing->getName(), $deptInfo['name']);
                    $existing->setName($deptInfo['name']);
                }
                if ($existing->getParent() !== $parentOrg) {
                    $changes[] = sprintf('филиал: %s -> %s', (string) $existing->getParent()?->getName(), (string) $parentOrg->getName());
                    $existing->setParent($parentOrg);
                }
                if ($changes !== []) {
                    $existing->setOnecSyncedAt($now);
                    $stats['depts_updated']++;
                    $details[] = ['Отдел', 'обновлён', implode('; ', $changes), $deptInfo['id']];
                }
                continue;
            }

            $newDept = new Department();
            $newDept->setName($deptInfo['name']);
            $newDept->setParent($parentOrg);
            $newDept->setOnecGuid($deptInfo['id']);
            $newDept->setOnecSyncedAt($now);

            if (!$dryRun) {
                $this->entityManager->persist($newDept);
            }
            $orgByGuid[$deptKey] = $newDept;
            $stats['depts_created']++;
            $details[] = ['Отдел', 'СОЗДАН', sprintf('[%s] %s', (string) $parentOrg->getName(), $deptInfo['name']), $deptInfo['id']];
        }

        return ['orgByGuid' => $orgByGuid, 'stats' => $stats, 'details' => $details];
    }

    /**
     * @param list<array<string, mixed>> $employees
     * @param array<string, AbstractOrganization> $orgByGuid
     * @return array{
     *     stats: array<string, int>,
     *     updatedDetails: list<array{0: string, 1: string, 2: string}>,
     *     createdDetails: list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     * }
     */
    private function syncUsers(
        array $employees,
        array $orgByGuid,
        \DateTimeImmutable $now,
        bool $dryRun,
        bool $noCreateUsers,
    ): array {
        // Группируем все записи 1С с hireDate по personId
        /** @var array<string, list<array<string, mixed>>> $recordsByPerson */
        $recordsByPerson = [];
        foreach ($employees as $employee) {
            $personId = trim((string) ($employee['personId'] ?? ''));
            if ($personId === '' || empty($employee['hireDate'])) {
                continue;
            }
            $recordsByPerson[strtolower($personId)][] = $employee;
        }

        // Загружаем существующих пользователей и занятые логины одним проходом
        /** @var list<User> $allDbUsers */
        $allDbUsers = $this->entityManager->getRepository(User::class)->findAll();

        /** @var array<string, User> $userByPersonId */
        $userByPersonId = [];
        /** @var array<string, true> $usedLogins */
        $usedLogins = [];

        foreach ($allDbUsers as $dbUser) {
            $login = $dbUser->getLogin();
            if ($login !== null && $login !== '') {
                $usedLogins[strtolower($login)] = true;
            }
            $pid = $dbUser->getOnecPersonId();
            if ($pid !== null && $pid !== '') {
                $userByPersonId[strtolower($pid)] = $dbUser;
            }
        }

        $stats = [
            'onec_persons_total' => count($recordsByPerson),
            'users_unchanged' => 0,
            'users_updated' => 0,
            'users_newly_dismissed' => 0,
            'users_rehired' => 0,
            'users_fio_changed' => 0,
            'users_created' => 0,
            'users_skipped_no_org' => 0,
            'users_skipped_no_create' => 0,
            'users_skipped_inactive' => 0,
            'users_skipped_deleted' => 0,
        ];
        $updatedDetails = [];
        $createdDetails = [];
        $pendingWrites = 0;

        foreach ($recordsByPerson as $personKey => $records) {
            [$best, $isActive] = $this->pickBestRecord($records);
            if ($best === null) {
                $stats['users_skipped_inactive']++;
                continue;
            }

            $existingUser = $userByPersonId[$personKey] ?? null;

            // --- Случай 1: Пользователь уже привязан в БД ---
            if ($existingUser !== null) {
                if ($existingUser->getDeletedAt() !== null) {
                    $stats['users_skipped_deleted']++;
                    continue;
                }

                $changes = $this->applyUpdatesToExistingUser($existingUser, $best, $isActive, $orgByGuid, $now, $stats);
                if ($changes === []) {
                    $stats['users_unchanged']++;
                    continue;
                }

                $stats['users_updated']++;
                $fio = trim(sprintf('%s %s %s', (string) $existingUser->getLastname(), (string) $existingUser->getFirstname(), (string) $existingUser->getPatronymic()));
                $updatedDetails[] = [
                    '#' . $existingUser->getId(),
                    $fio,
                    implode('; ', $changes),
                ];

                $pendingWrites++;
                if (!$dryRun && $pendingWrites >= self::FLUSH_BATCH_SIZE) {
                    $this->entityManager->flush();
                    $pendingWrites = 0;
                }
                continue;
            }

            // --- Случай 2: Нового человека нет в БД ---
            if (!$isActive) {
                $stats['users_skipped_inactive']++;
                continue;
            }

            if ($noCreateUsers) {
                $stats['users_skipped_no_create']++;
                continue;
            }

            $targetOrg = $this->resolveOrganization($best, $orgByGuid);
            if ($targetOrg === null) {
                $stats['users_skipped_no_org']++;
                continue;
            }

            $newUser = $this->createNewUserFromRecord($best, $targetOrg, $usedLogins, $now);
            if (!$dryRun) {
                $this->entityManager->persist($newUser);
            }
            $userByPersonId[$personKey] = $newUser;
            $stats['users_created']++;

            $fio = trim(sprintf('%s %s %s', (string) $newUser->getLastname(), (string) $newUser->getFirstname(), (string) $newUser->getPatronymic()));
            $createdDetails[] = [
                (string) $newUser->getLogin(),
                $fio,
                $newUser->getOrganization()?->getPath() ?? '—',
                $newUser->getProfession() ?? '—',
                $newUser->getTabNumber() ?? '—',
            ];

            $pendingWrites++;
            if (!$dryRun && $pendingWrites >= self::FLUSH_BATCH_SIZE) {
                $this->entityManager->flush();
                $pendingWrites = 0;
            }
        }

        if (!$dryRun && $pendingWrites > 0) {
            $this->entityManager->flush();
        }

        return [
            'stats' => $stats,
            'updatedDetails' => $updatedDetails,
            'createdDetails' => $createdDetails,
        ];
    }

    /**
     * Выбирает главную запись сотрудника для одного физического лица (personId).
     *
     * @param list<array<string, mixed>> $records
     * @return array{0: ?array<string, mixed>, 1: bool} [record, isActive]
     */
    private function pickBestRecord(array $records): array
    {
        $active = array_values(array_filter(
            $records,
            static fn (array $r): bool => OnecStaffSnapshotService::isActiveEmployee($r)
        ));

        if ($active !== []) {
            usort($active, static function (array $a, array $b): int {
                $scoreA = (!empty($a['department']) && !empty($a['position'])) ? 2 : (!empty($a['department']) ? 1 : 0);
                $scoreB = (!empty($b['department']) && !empty($b['position'])) ? 2 : (!empty($b['department']) ? 1 : 0);
                if ($scoreA !== $scoreB) {
                    return $scoreB <=> $scoreA;
                }

                return strcmp((string) ($b['hireDate'] ?? ''), (string) ($a['hireDate'] ?? ''));
            });

            return [$active[0], true];
        }

        // Все записи уволены или архивны — берём самую свежую с dismissalDate
        $dismissed = array_values(array_filter(
            $records,
            static fn (array $r): bool => !empty($r['dismissalDate'])
        ));

        if ($dismissed === []) {
            return [null, false];
        }

        usort($dismissed, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($b['dismissalDate'] ?? ''), (string) ($a['dismissalDate'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($b['hireDate'] ?? ''), (string) ($a['hireDate'] ?? ''));
        });

        return [$dismissed[0], false];
    }

    /**
     * Обновляет поля существующего пользователя. Возвращает список описаний реальных изменений.
     *
     * @param array<string, mixed> $record
     * @param array<string, AbstractOrganization> $orgByGuid
     * @param array<string, int> $stats
     * @return list<string>
     */
    private function applyUpdatesToExistingUser(
        User $user,
        array $record,
        bool $isActive,
        array $orgByGuid,
        \DateTimeImmutable $now,
        array &$stats,
    ): array {
        $changes = [];
        $fioChanged = false;

        $lastName = $this->cleanName($record['lastName'] ?? null);
        $firstName = $this->cleanName($record['firstName'] ?? null);
        $middleName = $this->cleanName($record['middleName'] ?? null);

        if ($lastName !== null && $user->getLastname() !== $lastName) {
            $changes[] = sprintf('фамилия: %s -> %s', (string) $user->getLastname(), $lastName);
            $user->setLastname($lastName);
            $fioChanged = true;
        }
        if ($firstName !== null && $user->getFirstname() !== $firstName) {
            $changes[] = sprintf('имя: %s -> %s', (string) $user->getFirstname(), $firstName);
            $user->setFirstname($firstName);
            $fioChanged = true;
        }
        if ($user->getPatronymic() !== $middleName && ($middleName !== null || $user->getPatronymic() !== null)) {
            $changes[] = sprintf('отчество: %s -> %s', $user->getPatronymic() ?? 'NULL', $middleName ?? 'NULL');
            $user->setPatronymic($middleName);
            $fioChanged = true;
        }

        if ($fioChanged) {
            $stats['users_fio_changed']++;
        }

        $empId = trim((string) ($record['id'] ?? ''));
        if ($empId !== '' && strtolower((string) $user->getOnecEmployeeId()) !== strtolower($empId)) {
            $changes[] = 'onec_employee_id';
            $user->setOnecEmployeeId($empId);
        }

        $tabNumber = $this->cleanString($record['tabNumber'] ?? null, 32);
        if ($tabNumber !== null && $user->getTabNumber() !== $tabNumber) {
            $changes[] = sprintf('таб: %s -> %s', $user->getTabNumber() ?? 'NULL', $tabNumber);
            $user->setTabNumber($tabNumber);
        }

        $birthDate = $this->parseDate($record['birthDate'] ?? null);
        if ($birthDate !== null && $user->getBirthDay()?->format('Y-m-d') !== $birthDate->format('Y-m-d')) {
            $changes[] = sprintf('др: %s -> %s', $user->getBirthDay()?->format('Y-m-d') ?? 'NULL', $birthDate->format('Y-m-d'));
            $user->setBirthDay($birthDate);
        }

        $hireDate = $this->parseDate($record['hireDate'] ?? null);
        if ($hireDate !== null && $user->getHiredAt()?->format('Y-m-d') !== $hireDate->format('Y-m-d')) {
            $changes[] = sprintf('приём: %s -> %s', $user->getHiredAt()?->format('Y-m-d') ?? 'NULL', $hireDate->format('Y-m-d'));
            $user->setHiredAt($hireDate);
        }

        $targetDismissal = $isActive ? null : $this->parseDate($record['dismissalDate'] ?? null);
        $currentDismissalStr = $user->getDismissalDate()?->format('Y-m-d');
        $targetDismissalStr = $targetDismissal?->format('Y-m-d');
        if ($currentDismissalStr !== $targetDismissalStr) {
            if ($currentDismissalStr === null && $targetDismissalStr !== null) {
                $stats['users_newly_dismissed']++;
                $changes[] = sprintf('УВОЛЕН (%s)', $targetDismissalStr);
            } elseif ($currentDismissalStr !== null && $targetDismissalStr === null) {
                $stats['users_rehired']++;
                $changes[] = sprintf('ПОВТОРНЫЙ ПРИЁМ (снято увольнение %s)', $currentDismissalStr);
            } else {
                $changes[] = sprintf('увольнение: %s -> %s', (string) $currentDismissalStr, (string) $targetDismissalStr);
            }
            $user->setDismissalDate($targetDismissal);
        }

        // Отдел и должность обновляем только для активных сотрудников (уволенным историю не затираем)
        if ($isActive) {
            $targetOrg = $this->resolveOrganization($record, $orgByGuid);
            if ($targetOrg !== null && $user->getOrganization() !== $targetOrg) {
                $changes[] = sprintf(
                    'отдел: %s -> %s',
                    $user->getOrganization()?->getName() ?? 'NULL',
                    (string) $targetOrg->getName()
                );
                $user->setOrganization($targetOrg);
            }

            $positionName = $this->cleanString($record['position']['name'] ?? null, 255);
            if ($positionName !== null && trim((string) $user->getProfession()) !== $positionName) {
                $changes[] = sprintf('должность: %s -> %s', $user->getProfession() ?? 'NULL', $positionName);
                $user->setProfession($positionName);
            }
        }

        if ($changes !== []) {
            $user->setOnecSyncedAt($now);
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, true> $usedLogins
     */
    private function createNewUserFromRecord(
        array $record,
        AbstractOrganization $organization,
        array &$usedLogins,
        \DateTimeImmutable $now,
    ): User {
        $lastName = $this->cleanName($record['lastName'] ?? null) ?? 'Сотрудник';
        $firstName = $this->cleanName($record['firstName'] ?? null) ?? 'БезИмени';
        $middleName = $this->cleanName($record['middleName'] ?? null);

        $login = $this->generateUniqueLogin($lastName, $firstName, $usedLogins);

        $user = new User();
        $user->setLogin($login);
        $user->setPassword(self::DEFAULT_PASSWORD_HASH);
        $user->setLastname($lastName);
        $user->setFirstname($firstName);
        $user->setPatronymic($middleName);
        $user->setOnecPersonId(trim((string) $record['personId']));
        $user->setOnecEmployeeId(trim((string) $record['id']));
        $user->setTabNumber($this->cleanString($record['tabNumber'] ?? null, 32));
        $user->setBirthDay($this->parseDate($record['birthDate'] ?? null));
        $user->setHiredAt($this->parseDate($record['hireDate'] ?? null));
        $user->setDismissalDate(null);
        $user->setOrganization($organization);
        $user->setProfession($this->cleanString($record['position']['name'] ?? null, 255));
        $user->setWorkerStatus(WorkerStatus::AT_WORK);
        $user->setWorkWithDocuments(false);
        $user->setOnecSyncedAt($now);

        return $user;
    }

    /**
     * @param array<string, true> $usedLogins
     */
    private function generateUniqueLogin(string $lastName, string $firstName, array &$usedLogins): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $candidate = $this->loginGenerator->generateLoginBase($lastName, $firstName);
            if ($candidate === '') {
                $candidate = 'user' . random_int(100000, 999999);
            }
            if (strlen($candidate) > 50) {
                $candidate = substr($candidate, 0, 46) . random_int(1000, 9999);
            }
            $lower = strtolower($candidate);
            if (!isset($usedLogins[$lower])) {
                $usedLogins[$lower] = true;

                return $candidate;
            }
        }

        $fallback = 'u' . bin2hex(random_bytes(6));
        $usedLogins[$fallback] = true;

        return $fallback;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, AbstractOrganization> $orgByGuid
     */
    private function resolveOrganization(array $record, array $orgByGuid): ?AbstractOrganization
    {
        $deptId = trim((string) ($record['department']['id'] ?? ''));
        if ($deptId !== '') {
            $dept = $orgByGuid[strtolower($deptId)] ?? null;
            if ($dept !== null && $dept->getDeletedAt() === null) {
                return $dept;
            }
        }

        $branchId = trim((string) ($record['branch']['id'] ?? ''));
        if ($branchId !== '') {
            $branch = $orgByGuid[strtolower($branchId)] ?? null;
            if ($branch !== null && $branch->getDeletedAt() === null) {
                return $branch;
            }
        }

        return null;
    }

    private function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return $dt instanceof \DateTimeImmutable ? $dt : null;
    }

    private function cleanName(mixed $value): ?string
    {
        return $this->cleanString($value, 50);
    }

    private function cleanString(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            $trimmed = mb_substr($trimmed, 0, $maxLength, 'UTF-8');
        }

        return $trimmed;
    }
}
