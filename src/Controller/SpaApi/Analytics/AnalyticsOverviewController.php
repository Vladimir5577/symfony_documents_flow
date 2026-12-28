<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics;

use App\Enum\Analytics\AnalyticsCategory;
use App\Service\Analytics\AnalyticsOverviewService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class AnalyticsOverviewController extends AbstractController
{
    private const SLUG_TO_CATEGORY = [
        'finance'            => AnalyticsCategory::Finance->value,
        'hr'                 => AnalyticsCategory::Hr->value,
        'mechanics'          => AnalyticsCategory::Mechanics->value,
        'citizen-appeals'    => AnalyticsCategory::CitizenAppeal->value,
        'clients-department' => AnalyticsCategory::ClientsDepartment->value,
    ];

    /**
     * Облегчённый обзор корневых метрик категории для главной страницы раздела:
     * текущее значение последней недели + средние и тренды за месяц, квартал (сезон) и год.
     */
    #[Route(
        '/spa/api/analytics/{category}/overview',
        name: 'spa_api_analytics_overview',
        requirements: ['category' => 'finance|hr|mechanics|citizen-appeals|clients-department'],
        methods: ['GET'],
    )]
    public function overview(
        string $category,
        AnalyticsOverviewService $overviewService,
    ): JsonResponse {
        $dbCategory = self::SLUG_TO_CATEGORY[$category] ?? null;
        if ($dbCategory === null) {
            return $this->json(['error' => 'Неизвестная категория аналитики'], 404);
        }

        return $this->json($overviewService->buildOverview($dbCategory));
    }
}
