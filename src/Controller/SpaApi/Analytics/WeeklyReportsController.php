<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics;

use App\Enum\Analytics\AnalyticsCategory;
use App\Service\Analytics\WeeklyReportTreeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class WeeklyReportsController extends AbstractController
{
    private const DEFAULT_LIMIT = 12;
    private const MAX_LIMIT = 100;

    #[Route('/spa/api/analytics/citizen-appeals/reports', name: 'spa_api_analytics_citizen_appeals_reports', defaults: ['category' => AnalyticsCategory::CitizenAppeal->value], methods: ['GET'])]
    #[Route('/spa/api/analytics/clients-department/reports', name: 'spa_api_analytics_clients_department_reports', defaults: ['category' => AnalyticsCategory::ClientsDepartment->value], methods: ['GET'])]
    #[Route('/spa/api/analytics/finance/reports', name: 'spa_api_analytics_finance_reports', defaults: ['category' => AnalyticsCategory::Finance->value], methods: ['GET'])]
    #[Route('/spa/api/analytics/hr/reports', name: 'spa_api_analytics_hr_reports', defaults: ['category' => AnalyticsCategory::Hr->value], methods: ['GET'])]
    #[Route('/spa/api/analytics/mechanics/reports', name: 'spa_api_analytics_mechanics_reports', defaults: ['category' => AnalyticsCategory::Mechanics->value], methods: ['GET'])]
    public function __invoke(Request $request, string $category, WeeklyReportTreeService $reports): JsonResponse
    {
        $from = $this->validateDateParam($request->query->get('from'));
        $to = $this->validateDateParam($request->query->get('to'));
        $limit = $request->query->getInt('limit', self::DEFAULT_LIMIT);
        $offset = $request->query->getInt('offset', 0);

        return $this->json($reports->buildWeeks(
            $category,
            $from,
            $to,
            $limit < 1 ? self::DEFAULT_LIMIT : min($limit, self::MAX_LIMIT),
            max(0, $offset),
        ));
    }

    private function validateDateParam(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
