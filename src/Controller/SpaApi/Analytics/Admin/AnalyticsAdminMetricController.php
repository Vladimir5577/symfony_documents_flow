<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Analytics\AnalyticsMetric;
use App\Enum\Analytics\AnalyticsCategory;
use App\Enum\Analytics\AnalyticsMetricAggregationType;
use App\Repository\Analytics\AnalyticsMetricRepository;
use App\Service\Analytics\AnalyticsMetricService;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/admin/metrics')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminMetricController extends AbstractController
{
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE = 100;

    private const METRIC_TYPES = [
        'number' => 'Число',
        'currency' => 'Валюта',
        'distance' => 'Расстояние',
        'liters' => 'Литры',
        'count' => 'Количество',
        'text' => 'Текст',
        'bool' => 'Да/Нет',
    ];

    private const AGGREGATION_LABELS = [
        'sum' => 'Сумма (sum)',
        'avg' => 'Среднее (avg)',
        'min' => 'Минимум (min)',
        'max' => 'Максимум (max)',
        'last' => 'Последнее (last)',
    ];

    private const INPUT_TYPES = [
        'text' => 'Текст',
        'number' => 'Число',
        'select' => 'Выпадающий список',
        'checkbox' => 'Флажок',
    ];

    public function __construct(
        private readonly AnalyticsMetricRepository $metricRepository,
        private readonly AnalyticsMetricService $metricService,
    ) {
    }

    #[Route('', name: 'spa_api_analytics_admin_metrics_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $request->query->getInt('page_size', self::DEFAULT_PAGE_SIZE)));

        $search = trim((string) $request->query->get('search', ''));
        $categoryRaw = trim((string) $request->query->get('category', ''));
        $category = $categoryRaw !== '' ? AnalyticsCategory::tryFrom($categoryRaw) : null;
        $type = trim((string) $request->query->get('type', ''));
        $isActiveRaw = trim((string) $request->query->get('is_active', ''));
        $isActive = match ($isActiveRaw) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
        $sort = trim((string) $request->query->get('sort', ''));
        $order = strtolower(trim((string) $request->query->get('order', 'asc'))) === 'desc' ? 'DESC' : 'ASC';

        $totalItems = (int) $this->createFilteredQueryBuilder($search, $category, $type, $isActive)
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $totalPages = max(1, (int) ceil($totalItems / $pageSize));
        $page = min($page, $totalPages);

        $metrics = [];
        if ($totalItems > 0) {
            $qb = $this->createFilteredQueryBuilder($search, $category, $type, $isActive);
            if ($sort === 'businessKey' || $sort === 'business_key') {
                $qb->orderBy('m.businessKey', $order)->addOrderBy('m.id', 'ASC');
            } else {
                $qb->orderBy('m.id', 'ASC');
            }

            /** @var AnalyticsMetric[] $metrics */
            $metrics = $qb
                ->setFirstResult(($page - 1) * $pageSize)
                ->setMaxResults($pageSize)
                ->getQuery()
                ->getResult();
        }

        return $this->json([
            'items' => array_map($this->formatMetric(...), $metrics),
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_items' => $totalItems,
                'items_per_page' => $pageSize,
            ],
            'meta' => $this->buildMeta(),
        ]);
    }

    private function createFilteredQueryBuilder(
        string $search,
        ?AnalyticsCategory $category,
        string $type,
        ?bool $isActive,
    ): QueryBuilder {
        $qb = $this->metricRepository->createQueryBuilder('m');

        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search));
            $qb->andWhere("LOWER(m.name) LIKE :search ESCAPE '!' OR LOWER(m.businessKey) LIKE :search ESCAPE '!'")
                ->setParameter('search', '%' . $escaped . '%');
        }
        if ($category !== null) {
            $qb->andWhere('m.category = :category')->setParameter('category', $category);
        }
        if ($type !== '') {
            $qb->andWhere('m.type = :type')->setParameter('type', $type);
        }
        if ($isActive !== null) {
            $qb->andWhere('m.isActive = :isActive')->setParameter('isActive', $isActive);
        }

        return $qb;
    }

    #[Route('', name: 'spa_api_analytics_admin_metrics_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $parsed = $this->parseMetricPayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        $normalizedKey = strtolower($parsed['businessKey']);
        if ($this->metricRepository->findOneBy(['businessKey' => $normalizedKey]) !== null) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_BUSINESS_KEY_TAKEN], Response::HTTP_CONFLICT);
        }

        try {
            $metric = $this->metricService->create(
                businessKey: $parsed['businessKey'],
                name: $parsed['name'],
                type: $parsed['type'],
                unit: $parsed['unit'],
                aggregationType: $parsed['aggregationType'],
                inputType: $parsed['inputType'],
                category: $parsed['category'],
                isActive: $parsed['isActive'],
            );
        } catch (\RuntimeException|UniqueConstraintViolationException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_BUSINESS_KEY_TAKEN], Response::HTTP_CONFLICT);
        }

        return $this->json(['item' => $this->formatMetric($metric)], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'spa_api_analytics_admin_metrics_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $metric = $this->metricService->findById($id);
        if (!$metric) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $parsed = $this->parseMetricPayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        $normalizedKey = strtolower($parsed['businessKey']);
        $existing = $this->metricRepository->findOneBy(['businessKey' => $normalizedKey]);
        if ($existing !== null && $existing->getId() !== $metric->getId()) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_BUSINESS_KEY_TAKEN], Response::HTTP_CONFLICT);
        }

        try {
            $this->metricService->update(
                metric: $metric,
                businessKey: $parsed['businessKey'],
                name: $parsed['name'],
                type: $parsed['type'],
                unit: $parsed['unit'],
                aggregationType: $parsed['aggregationType'],
                inputType: $parsed['inputType'],
                category: $parsed['category'],
                isActive: $parsed['isActive'],
            );
        } catch (\RuntimeException|UniqueConstraintViolationException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_BUSINESS_KEY_TAKEN], Response::HTTP_CONFLICT);
        }

        return $this->json(['item' => $this->formatMetric($metric)]);
    }

    #[Route('/{id}', name: 'spa_api_analytics_admin_metrics_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $metric = $this->metricService->findById($id);
        if (!$metric) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->metricService->delete($metric);
        } catch (ForeignKeyConstraintViolationException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_IN_USE], Response::HTTP_CONFLICT);
        }

        return $this->json(['deleted' => true]);
    }

    /**
     * @return array{
     *     businessKey: string,
     *     name: string,
     *     type: string,
     *     unit: string,
     *     aggregationType: AnalyticsMetricAggregationType,
     *     inputType: ?string,
     *     category: AnalyticsCategory,
     *     isActive: bool
     * }|JsonResponse
     */
    private function parseMetricPayload(Request $request): array|JsonResponse
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $businessKey = is_scalar($payload['businessKey'] ?? null) ? trim((string) $payload['businessKey']) : '';
        if ($businessKey === '' || mb_strlen($businessKey) > 128) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_BUSINESS_KEY_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        $name = is_scalar($payload['name'] ?? null) ? trim((string) $payload['name']) : '';
        if ($name === '' || mb_strlen($name) > 255) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        $type = is_scalar($payload['type'] ?? null) ? trim((string) $payload['type']) : '';
        if (!array_key_exists($type, self::METRIC_TYPES)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_TYPE_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $unit = is_scalar($payload['unit'] ?? null) ? trim((string) $payload['unit']) : '';
        if ($unit === '' || mb_strlen($unit) > 32) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_UNIT_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        $aggregationRaw = is_scalar($payload['aggregationType'] ?? null) ? trim((string) $payload['aggregationType']) : '';
        $aggregationType = AnalyticsMetricAggregationType::tryFrom($aggregationRaw);
        if ($aggregationType === null) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_AGGREGATION_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $inputRaw = $payload['inputType'] ?? null;
        $inputType = is_scalar($inputRaw) && trim((string) $inputRaw) !== '' ? trim((string) $inputRaw) : null;
        if ($inputType !== null && !array_key_exists($inputType, self::INPUT_TYPES)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_INPUT_TYPE_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $categoryRaw = is_scalar($payload['category'] ?? null) ? trim((string) $payload['category']) : '';
        $category = AnalyticsCategory::tryFrom($categoryRaw);
        if ($category === null) {
            return $this->json(['error' => SpaApiError::ANALYTICS_METRIC_CATEGORY_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $isActive = (bool) ($payload['isActive'] ?? true);

        return [
            'businessKey' => $businessKey,
            'name' => $name,
            'type' => $type,
            'unit' => $unit,
            'aggregationType' => $aggregationType,
            'inputType' => $inputType,
            'category' => $category,
            'isActive' => $isActive,
        ];
    }

    /** @return array<string, mixed> */
    private function formatMetric(AnalyticsMetric $metric): array
    {
        $type = (string) $metric->getType();
        $category = $metric->getCategory();
        $aggr = $metric->getAggregationType()->value;

        return [
            'id' => $metric->getId(),
            'businessKey' => (string) $metric->getBusinessKey(),
            'name' => (string) $metric->getName(),
            'category' => $category?->value,
            'categoryLabel' => $category?->label(),
            'type' => $type,
            'typeLabel' => self::METRIC_TYPES[$type] ?? $type,
            'unit' => (string) $metric->getUnit(),
            'aggregationType' => $aggr,
            'aggregationTypeLabel' => self::AGGREGATION_LABELS[$aggr] ?? $aggr,
            'inputType' => $metric->getInputType(),
            'isActive' => $metric->isActive(),
            'createdAt' => $metric->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updatedAt' => $metric->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function buildMeta(): array
    {
        return [
            'categories' => array_map(
                static fn (AnalyticsCategory $c): array => ['value' => $c->value, 'label' => $c->label()],
                AnalyticsCategory::cases(),
            ),
            'types' => array_map(
                static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
                array_keys(self::METRIC_TYPES),
                array_values(self::METRIC_TYPES),
            ),
            'distinctTypes' => $this->metricService->findDistinctTypes(),
            'aggregationTypes' => array_map(
                static fn (AnalyticsMetricAggregationType $a): array => [
                    'value' => $a->value,
                    'label' => self::AGGREGATION_LABELS[$a->value] ?? $a->value,
                ],
                AnalyticsMetricAggregationType::cases(),
            ),
            'inputTypes' => array_map(
                static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
                array_keys(self::INPUT_TYPES),
                array_values(self::INPUT_TYPES),
            ),
        ];
    }
}
