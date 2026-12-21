<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Analytics\AnalyticsReport;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsReportStatus;
use Doctrine\ORM\EntityManagerInterface;

final class ApproveReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FillReportValueService $fillService,
    ) {
    }

    /**
     * Подтвердить отчёт: draft -> confirmed.
     * Проверяет полноту по required-метрикам.
     */
    public function confirm(AnalyticsReport $report, User $approvedBy): void
    {
        if ($report->getStatus() !== AnalyticsReportStatus::Draft) {
            throw new \RuntimeException('Подтвердить можно только черновик.');
        }

        if (!$this->fillService->checkComplete($report)) {
            throw new \RuntimeException('Отчёт неполный и был сохранен как черновик: не все обязательные метрики заполнены.');
        }

        $report->setStatus(AnalyticsReportStatus::Confirmed);
        $report->setApprovedBy($approvedBy);
        $report->setApprovedAt(new \DateTimeImmutable());
        $this->em->flush();
    }
}
