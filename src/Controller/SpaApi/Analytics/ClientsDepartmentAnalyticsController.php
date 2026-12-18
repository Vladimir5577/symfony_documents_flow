<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics;

use App\Service\Analytics\ClientsDepartmentReportTreeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ClientsDepartmentAnalyticsController extends AbstractController
{
    private const DEFAULT_LIMIT = 12;
    private const MAX_LIMIT = 100;
    private const DATE_REGEX = '/^\d{4}-\d{2}-\d{2}$/';

    /**
     * Отчёты «Абонентский отдел» в виде дерева метрик по неделям.
     * Формат:
     *   { availableWeeks: [{ startDate, endDate }], weeks: [{ startDate, endDate, reports: [...] }] }
     */
    #[Route('/spa/api/analytics/clients-department/reports', name: 'spa_api_analytics_clients_department_reports', methods: ['GET'])]
    public function reports(
        Request $request,
        ClientsDepartmentReportTreeService $clientsDepartmentReportTreeService,
    ): JsonResponse {
        $from = $this->validateDateParam($request->query->get('from'));
        $to   = $this->validateDateParam($request->query->get('to'));

        $limit  = $request->query->getInt('limit', self::DEFAULT_LIMIT);
        $offset = $request->query->getInt('offset', 0);

        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        } elseif ($limit > self::MAX_LIMIT) {
            $limit = self::MAX_LIMIT;
        }
        if ($offset < 0) {
            $offset = 0;
        }

        return $this->json(
            $clientsDepartmentReportTreeService->buildWeeks($from, $to, $limit, $offset),
        );
    }

    private function validateDateParam(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        return preg_match(self::DATE_REGEX, $value) === 1 ? $value : null;
    }
}
