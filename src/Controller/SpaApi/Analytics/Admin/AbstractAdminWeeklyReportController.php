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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Общая база для админских контроллеров пакетного формирования еженедельных отчётов.
 */
abstract class AbstractAdminWeeklyReportController extends AbstractController
{
    protected const REPORT_TIMEZONE = 'Europe/Moscow';
    protected const MAX_WEEKS = 52;
    protected const MAX_WARNING_IDS = 20;

    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly AnalyticsBoardRepository $boardRepository,
        protected readonly AnalyticsPeriodRepository $periodRepository,
        protected readonly AnalyticsReportRepository $reportRepository,
        protected readonly UserRepository $userRepository,
        protected readonly FillReportValueService $fillService,
        protected readonly ApproveReportService $approveService,
    ) {
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    protected function decodeJsonBody(Request $request): array|JsonResponse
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
    protected function resolveTargetWeeks(array $payload): array|JsonResponse
    {
        $tz = new \DateTimeZone(static::REPORT_TIMEZONE);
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
            if (\count($weeks) > static::MAX_WEEKS) {
                return $this->json(
                    ['error' => sprintf('Слишком большой диапазон (максимум %d недели за один запрос).', static::MAX_WEEKS)],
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

    protected function parseDate(string $raw, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($raw === '') {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);

        return ($dt !== false && $dt->format('Y-m-d') === $raw) ? $dt : null;
    }

    protected function isoWeekMonday(\DateTimeImmutable $date, \DateTimeZone $tz): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', $tz))
            ->setISODate((int) $date->format('o'), (int) $date->format('W'))
            ->setTime(0, 0, 0);
    }

    /**
     * @param list<string> $requiredKeys
     *
     * @return array{
     *     board: AnalyticsBoard,
     *     version: AnalyticsBoardVersion,
     *     metricMap: array<string, AnalyticsBoardVersionMetric>
     * }|JsonResponse
     */
    protected function resolveWeeklyBoardContext(AnalyticsCategory $category, array $requiredKeys): array|JsonResponse
    {
        $board = $this->boardRepository->findOneBy(['category' => $category]);
        if (!$board instanceof AnalyticsBoard) {
            return $this->json(
                ['error' => sprintf('Доска с категорией %s не найдена.', $category->value)],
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

        $metricMap = $this->indexVersionMetrics($activeVersion);

        $missing = array_values(array_filter(
            $requiredKeys,
            static fn (string $key): bool => !isset($metricMap[$key]),
        ));
        if ($missing !== []) {
            return $this->json(
                [
                    'error' => sprintf(
                        'В активной версии доски «%s» (v%d) отсутствуют метрики: %s.',
                        $board->getName(),
                        $activeVersion->getVersionNumber(),
                        implode(', ', $missing),
                    ),
                ],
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
     * @return array<string, AnalyticsBoardVersionMetric>
     */
    protected function indexVersionMetrics(AnalyticsBoardVersion $version): array
    {
        $metricMap = [];
        foreach ($version->getVersionMetrics() as $vm) {
            $key = $vm->getMetric()?->getBusinessKey();
            if ($key !== null && $key !== '' && $vm->getId() !== null) {
                $metricMap[$key] = $vm;
            }
        }

        return $metricMap;
    }

    /**
     * @param list<int> $ids
     */
    protected function formatWarningIds(array $ids): string
    {
        $shownIds = \array_slice($ids, 0, static::MAX_WARNING_IDS);
        $restCount = \count($ids) - \count($shownIds);

        return '#' . implode(', #', $shownIds) . ($restCount > 0 ? sprintf(' и ещё %d', $restCount) : '');
    }

    /**
     * @param list<\DateTimeImmutable> $mondayDates
     *
     * @return array<string, array{id: int, status: string, statusLabel: string, periodLabel: string}>
     */
    protected function findExistingReportsByStartDate(AnalyticsBoard $board, array $mondayDates): array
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

    protected function getOrCreateWeeklyPeriod(\DateTimeImmutable $monday): AnalyticsPeriod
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

    /**
     * Создаёт или перезаписывает/частично обновляет отчёт за указанную неделю,
     * заполняет значения/пояснения и при $confirm утверждает.
     *
     * @param array<int, string>            $values
     * @param array<int, array<int, mixed>> $notes
     *
     * @return array{id: int|null, status: string, overwritten: bool, periodLabel: string}
     */
    protected function upsertWeeklyReport(
        AnalyticsBoard $board,
        AnalyticsBoardVersion $activeVersion,
        \DateTimeImmutable $monday,
        array $values,
        array $notes,
        User $author,
        User $approver,
        bool $confirm,
        bool $partial = false,
    ): array {
        $period = $this->getOrCreateWeeklyPeriod($monday);
        $existing = $this->reportRepository->findOneBy([
            'board' => $board,
            'period' => $period,
        ]);

        if ($existing instanceof AnalyticsReport) {
            if (!$partial) {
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
            } elseif (!$confirm) {
                $existing->setStatus(AnalyticsReportStatus::Draft);
                $existing->setApprovedBy(null);
                $existing->setApprovedAt(null);
                $this->em->flush();
            }

            $report = $existing;
            $overwritten = true;
        } else {
            $report = new AnalyticsReport();
            $report->setBoardVersion($activeVersion);
            $report->setPeriod($period);
            $report->setCreatedBy($author);

            $this->em->persist($report);
            $this->em->flush();

            $overwritten = false;
        }

        $this->fillService->fillValues($report, $values, $author, forceEdit: true, notes: $notes);

        if ($confirm) {
            if ($report->getStatus() === AnalyticsReportStatus::Confirmed) {
                $report->setApprovedBy($approver);
                $report->setApprovedAt(new \DateTimeImmutable());
                $this->em->flush();
            } else {
                $this->approveService->confirm($report, $approver);
            }
        }

        return [
            'id' => $report->getId(),
            'status' => $report->getStatus()?->value ?? AnalyticsReportStatus::Draft->value,
            'overwritten' => $overwritten,
            'periodLabel' => $period->getHumanLabel(),
        ];
    }

    protected function resolveFirstAdmin(): ?User
    {
        $admins = $this->userRepository->findByRoleName('ROLE_ADMIN');
        if ($admins === []) {
            return null;
        }

        usort($admins, static fn (User $a, User $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));

        return $admins[0];
    }
}
