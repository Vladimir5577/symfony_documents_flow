<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Analytics\AnalyticsBoard;
use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\Analytics\AnalyticsReport;
use App\Enum\Analytics\AnalyticsPeriodType;
use App\Repository\Analytics\AnalyticsReportRepository;
use Doctrine\ORM\EntityManagerInterface;

final class CreateReportService
{
    private const REPORT_TIMEZONE = 'Europe/Moscow';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsReportRepository $reportRepository,
    ) {
    }

    public function findById(int $id): ?AnalyticsReport
    {
        return $this->reportRepository->find($id);
    }

    /**
     * Текущий период доски (без создания в БД).
     */
    public function findCurrentPeriodForBoard(AnalyticsBoard $board): ?AnalyticsPeriod
    {
        $type = $board->getPeriodType();
        $currentStart = $this->currentPeriodStartDate($type, $this->nowInReportTimezone());

        return $this->em->getRepository(AnalyticsPeriod::class)->findOneBy([
            'type' => $type,
            'startDate' => $currentStart,
        ]);
    }

    /**
     * Подпись текущего периода для формы нового отчёта.
     */
    public function getCurrentPeriodDisplayLabel(AnalyticsBoard $board): string
    {
        $period = $this->findCurrentPeriodForBoard($board);
        if ($period !== null) {
            return $period->getDisplayLabel();
        }

        return $this->nowInReportTimezone()->format('d.m.Y');
    }

    /**
     * Список периодов доски: дозаполняет пропуски от самого позднего до текущего.
     *
     * @return AnalyticsPeriod[]
     */
    public function getAvailablePeriodsForBoard(AnalyticsBoard $board): array
    {
        $this->ensurePeriodsUpToCurrent($board);

        return $this->em->getRepository(AnalyticsPeriod::class)->findBy(
            ['type' => $board->getPeriodType()],
            ['startDate' => 'DESC'],
        );
    }

    /**
     * Создать новый отчёт (draft) для доски.
     * Находит текущую активную версию доски и определяет период по типу доски.
     */
    public function createReportForBoard(int $boardId, object $createdBy): AnalyticsReport
    {
        $boardRepo = $this->em->getRepository(AnalyticsBoard::class);
        $board = $boardRepo->find($boardId);
        if (!$board) {
            throw new \RuntimeException('Доска не найдена.');
        }

        $activeVersion = $board->getActiveVersion();
        if (!$activeVersion) {
            throw new \RuntimeException('У доски «' . $board->getName() . '» нет активной версии.');
        }

        $period = $this->getOrCreateCurrentPeriod($board);

        $existing = $this->reportRepository->findOneBy([
            'board' => $board,
            'period' => $period,
        ]);
        if ($existing) {
            throw new \RuntimeException('Отчёт для этой доски и периода уже существует.');
        }

        $report = new AnalyticsReport();
        $report->setBoardVersion($activeVersion);
        $report->setPeriod($period);
        $report->setCreatedBy($createdBy);

        $this->em->persist($report);
        $this->em->flush();

        return $report;
    }

    private function getOrCreateCurrentPeriod(AnalyticsBoard $board): AnalyticsPeriod
    {
        $this->ensurePeriodsUpToCurrent($board);

        $type = $board->getPeriodType();
        $currentStart = $this->currentPeriodStartDate($type, $this->nowInReportTimezone());

        return $this->ensurePeriodExists($type, $currentStart);
    }

    private function ensurePeriodsUpToCurrent(AnalyticsBoard $board): void
    {
        $type = $board->getPeriodType();
        $periodRepo = $this->em->getRepository(AnalyticsPeriod::class);
        $existing = $periodRepo->findBy(['type' => $type], ['startDate' => 'ASC']);

        $currentStart = $this->currentPeriodStartDate($type, $this->nowInReportTimezone());

        if ($existing === []) {
            $this->ensurePeriodExists($type, $currentStart);

            return;
        }

        $latestStart = $existing[array_key_last($existing)]->getStartDate();

        if ($currentStart > $latestStart) {
            $this->ensurePeriodsInRange($type, $latestStart, $currentStart);
        }
    }

    private function ensurePeriodsInRange(
        AnalyticsPeriodType $type,
        \DateTimeImmutable $minStart,
        \DateTimeImmutable $maxStart,
    ): void {
        $cursor = $minStart;

        while ($cursor <= $maxStart) {
            $candidate = $this->ensurePeriodExists($type, $cursor);
            $cursor = $this->nextPeriodStartDate($type, $candidate->getStartDate());
        }
    }

    private function ensurePeriodExists(
        AnalyticsPeriodType $type,
        \DateTimeImmutable $startDate,
    ): AnalyticsPeriod {
        $candidate = $this->makePeriodForStartDate($type, $startDate);
        $periodRepo = $this->em->getRepository(AnalyticsPeriod::class);
        $existing = $periodRepo->findOneBy([
            'type' => $candidate->getType(),
            'startDate' => $candidate->getStartDate(),
        ]);
        if ($existing instanceof AnalyticsPeriod) {
            return $existing;
        }

        $this->em->getConnection()->executeStatement(
            'INSERT INTO analytics_periods (type, start_date, end_date) VALUES (:type, :startDate, :endDate) ON CONFLICT (type, start_date) DO NOTHING',
            [
                'type' => $candidate->getType()->value,
                'startDate' => $candidate->getStartDate()->format('Y-m-d'),
                'endDate' => $candidate->getEndDate()->format('Y-m-d'),
            ],
        );

        /** @var AnalyticsPeriod $period */
        $period = $periodRepo->findOneBy([
            'type' => $candidate->getType(),
            'startDate' => $candidate->getStartDate(),
        ]);

        return $period;
    }

    private function makePeriodForStartDate(
        AnalyticsPeriodType $type,
        \DateTimeImmutable $startDate,
    ): AnalyticsPeriod {
        return match ($type) {
            AnalyticsPeriodType::Daily => AnalyticsPeriod::forDate($startDate),
            AnalyticsPeriodType::Weekly => AnalyticsPeriod::forIsoWeek(
                (int) $startDate->format('o'),
                (int) $startDate->format('W'),
            ),
            AnalyticsPeriodType::Monthly => AnalyticsPeriod::forMonth(
                (int) $startDate->format('Y'),
                (int) $startDate->format('n'),
            ),
        };
    }

    private function nextPeriodStartDate(
        AnalyticsPeriodType $type,
        \DateTimeImmutable $startDate,
    ): \DateTimeImmutable {
        return match ($type) {
            AnalyticsPeriodType::Daily => $startDate->modify('+1 day'),
            AnalyticsPeriodType::Weekly => $startDate->modify('+7 days'),
            AnalyticsPeriodType::Monthly => $startDate->modify('first day of next month'),
        };
    }

    private function currentPeriodStartDate(AnalyticsPeriodType $type, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return match ($type) {
            AnalyticsPeriodType::Daily => $now->setTime(0, 0, 0),
            AnalyticsPeriodType::Weekly => (new \DateTimeImmutable())->setISODate(
                (int) $now->format('o'),
                (int) $now->format('W'),
            )->setTime(0, 0, 0),
            AnalyticsPeriodType::Monthly => new \DateTimeImmutable(sprintf('%s-%s-01', $now->format('Y'), $now->format('m'))),
        };
    }

    private function nowInReportTimezone(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::REPORT_TIMEZONE));
    }
}
