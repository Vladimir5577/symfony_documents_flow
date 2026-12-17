<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics\Admin;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Analytics\AnalyticsBoard;
use App\Entity\Analytics\AnalyticsBoardVersion;
use App\Entity\Analytics\AnalyticsBoardVersionMetric;
use App\Entity\Analytics\AnalyticsMetric;
use App\Entity\Analytics\AnalyticsReport;
use App\Entity\Analytics\AnalyticsReportValue;
use App\Entity\User\Role;
use App\Enum\Analytics\AnalyticsCategory;
use App\Enum\Analytics\AnalyticsPeriodType;
use App\Repository\Analytics\AnalyticsMetricRepository;
use App\Repository\User\RoleRepository;
use App\Service\Analytics\BoardService;
use App\Service\Analytics\CloneBoardVersionService;
use App\Service\Analytics\PublishBoardVersionService;
use App\Service\Analytics\VersionMetricTreeBuilder;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/admin/boards')]
#[IsGranted('ROLE_ADMIN')]
final class AnalyticsAdminBoardController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BoardService $boardService,
        private readonly CloneBoardVersionService $cloneService,
        private readonly PublishBoardVersionService $publishService,
        private readonly AnalyticsMetricRepository $metricRepository,
        private readonly RoleRepository $roleRepository,
        private readonly VersionMetricTreeBuilder $metricTreeBuilder,
    ) {
    }

    #[Route('', name: 'spa_api_analytics_admin_boards_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        /** @var AnalyticsBoard[] $boards */
        $boards = $this->em->createQueryBuilder()
            ->select('b', 'v', 'r', 'av')
            ->from(AnalyticsBoard::class, 'b')
            ->leftJoin('b.boardVersions', 'v')
            ->leftJoin('b.belongsToRole', 'r')
            ->leftJoin('b.activeVersion', 'av')
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();

        $reportCounts = $this->countReportsByVersion();
        $metricCounts = $this->countMetricsByVersion();

        return $this->json([
            'items' => array_map(
                fn (AnalyticsBoard $board): array => $this->formatBoard($board, $reportCounts, $metricCounts),
                $boards,
            ),
            'meta' => $this->buildMeta(),
        ]);
    }

    #[Route('', name: 'spa_api_analytics_admin_boards_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $parsed = $this->parseBoardPayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        try {
            $board = $this->boardService->create(
                name: $parsed['name'],
                description: $parsed['description'],
                category: $parsed['category'],
                periodType: $parsed['periodType'],
                belongsToRole: $parsed['belongsToRole'],
            );
        } catch (\RuntimeException $e) {
            if ($e->getPrevious() instanceof UniqueConstraintViolationException) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_NAME_TAKEN], Response::HTTP_CONFLICT);
            }

            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $this->em->refresh($board);

        return $this->json(['item' => $this->formatBoard($board, [], [])], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'spa_api_analytics_admin_boards_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $board = $this->findBoardOrResponse($id);
        if ($board instanceof JsonResponse) {
            return $board;
        }

        return $this->json([
            'item' => $this->formatBoard(
                $board,
                $this->countReportsByVersion($board),
                $this->countMetricsByVersion($board),
            ),
            'meta' => $this->buildMeta(),
        ]);
    }

    #[Route('/{id}', name: 'spa_api_analytics_admin_boards_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $board = $this->findBoardOrResponse($id);
        if ($board instanceof JsonResponse) {
            return $board;
        }

        $parsed = $this->parseBoardPayload($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        if ($parsed['periodType'] !== $board->getPeriodType() && !$this->boardService->canChangePeriodType($board)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_PERIOD_TYPE_LOCKED], Response::HTTP_CONFLICT);
        }

        if ($parsed['category'] !== $board->getCategory() && !$this->boardService->canChangeCategory($board)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_CATEGORY_LOCKED], Response::HTTP_CONFLICT);
        }

        try {
            $this->boardService->update(
                board: $board,
                name: $parsed['name'],
                description: $parsed['description'],
                periodType: $parsed['periodType'],
                category: $parsed['category'],
                belongsToRole: $parsed['belongsToRole'],
            );
        } catch (\RuntimeException $e) {
            if ($e->getPrevious() instanceof UniqueConstraintViolationException) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_NAME_TAKEN], Response::HTTP_CONFLICT);
            }

            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'item' => $this->formatBoard(
                $board,
                $this->countReportsByVersion($board),
                $this->countMetricsByVersion($board),
            ),
        ]);
    }

    #[Route('/{id}', name: 'spa_api_analytics_admin_boards_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $board = $this->findBoardOrResponse($id);
        if ($board instanceof JsonResponse) {
            return $board;
        }

        if ($this->boardService->hasAnyReports($board)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_IN_USE], Response::HTTP_CONFLICT);
        }

        try {
            $this->em->wrapInTransaction(function () use ($board): void {
                $versions = $board->getBoardVersions()->toArray();
                if ($versions !== []) {
                    // parent_id имеет ON DELETE RESTRICT NOT DEFERRABLE: сначала обнуляем связи внутри версий доски
                    $this->em->createQueryBuilder()
                        ->update(AnalyticsBoardVersionMetric::class, 'bvm')
                        ->set('bvm.parent', ':null')
                        ->where('bvm.boardVersion IN (:versions)')
                        ->setParameter('null', null)
                        ->setParameter('versions', $versions)
                        ->getQuery()
                        ->execute();
                }

                if ($board->getActiveVersion() !== null) {
                    $board->setActiveVersion(null);
                    $this->em->flush();
                }

                $this->boardService->delete($board);
            });
        } catch (ForeignKeyConstraintViolationException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_IN_USE], Response::HTTP_CONFLICT);
        }

        return $this->json(['deleted' => true]);
    }

    #[Route('/{id}/clone', name: 'spa_api_analytics_admin_boards_clone', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cloneVersion(int $id, Request $request): JsonResponse
    {
        $board = $this->findBoardOrResponse($id);
        if ($board instanceof JsonResponse) {
            return $board;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $sourceVersionId = (int) ($payload['sourceVersionId'] ?? 0);
        $sourceVersion = $this->findBoardVersion($board, $sourceVersionId);
        if (!$sourceVersion) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $newVersion = $this->cloneService->cloneFromVersion($sourceVersion);
        $this->em->refresh($board);
        $this->em->refresh($newVersion);

        $reportCounts = $this->countReportsByVersion($board);
        $metricCounts = $this->countMetricsByVersion($board);

        return $this->json([
            'version' => $this->formatVersion($board, $newVersion, $reportCounts, $metricCounts),
            'board' => $this->formatBoard($board, $reportCounts, $metricCounts),
        ], Response::HTTP_CREATED);
    }

    #[Route(
        '/{id}/versions/{versionId}/publish',
        name: 'spa_api_analytics_admin_boards_version_publish',
        requirements: ['id' => '\d+', 'versionId' => '\d+'],
        methods: ['POST'],
    )]
    public function publishVersion(int $id, int $versionId): JsonResponse
    {
        $resolved = $this->findBoardAndVersionOrResponse($id, $versionId);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        ['board' => $board, 'version' => $version] = $resolved;

        $this->publishService->activate($version);

        return $this->json([
            'board' => $this->formatBoard(
                $board,
                $this->countReportsByVersion($board),
                $this->countMetricsByVersion($board),
            ),
        ]);
    }

    #[Route(
        '/{id}/versions/{versionId}',
        name: 'spa_api_analytics_admin_boards_version_delete',
        requirements: ['id' => '\d+', 'versionId' => '\d+'],
        methods: ['DELETE'],
    )]
    public function deleteVersion(int $id, int $versionId): JsonResponse
    {
        $resolved = $this->findBoardAndVersionOrResponse($id, $versionId);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        ['board' => $board, 'version' => $version] = $resolved;

        if ($board->getActiveVersion()?->getId() === $version->getId()) {
            return $this->json(
                ['error' => SpaApiError::ANALYTICS_BOARD_VERSION_ACTIVE_DELETE_FORBIDDEN],
                Response::HTTP_CONFLICT,
            );
        }

        if ($this->boardService->hasReportsForVersion($version)) {
            return $this->json(
                ['error' => SpaApiError::ANALYTICS_BOARD_VERSION_HAS_REPORTS],
                Response::HTTP_CONFLICT,
            );
        }

        try {
            $this->em->wrapInTransaction(function () use ($board, $version): void {
                // Обнуляем parent_id внутри версии, иначе каскадное DELETE споткнётся о FK parent_id ON DELETE RESTRICT
                $this->em->createQueryBuilder()
                    ->update(AnalyticsBoardVersionMetric::class, 'bvm')
                    ->set('bvm.parent', ':null')
                    ->where('bvm.boardVersion = :version')
                    ->setParameter('null', null)
                    ->setParameter('version', $version)
                    ->getQuery()
                    ->execute();

                $board->removeBoardVersion($version);
                $this->boardService->removeVersion($version);
                $this->boardService->flush();
            });
        } catch (ForeignKeyConstraintViolationException) {
            return $this->json(
                ['error' => SpaApiError::ANALYTICS_BOARD_VERSION_HAS_REPORTS],
                Response::HTTP_CONFLICT,
            );
        }

        return $this->json([
            'deleted' => true,
            'board' => $this->formatBoard(
                $board,
                $this->countReportsByVersion($board),
                $this->countMetricsByVersion($board),
            ),
        ]);
    }

    #[Route(
        '/{id}/versions/{versionId}',
        name: 'spa_api_analytics_admin_boards_version_show',
        requirements: ['id' => '\d+', 'versionId' => '\d+'],
        methods: ['GET'],
    )]
    public function showVersion(int $id, int $versionId): JsonResponse
    {
        $resolved = $this->findBoardAndVersionOrResponse($id, $versionId);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return $this->json($this->buildVersionEditorPayload($resolved['board'], $resolved['version']));
    }

    #[Route(
        '/{id}/versions/{versionId}/metrics',
        name: 'spa_api_analytics_admin_boards_version_metrics_update',
        requirements: ['id' => '\d+', 'versionId' => '\d+'],
        methods: ['PUT'],
    )]
    public function updateVersionMetrics(int $id, int $versionId, Request $request): JsonResponse
    {
        $resolved = $this->findBoardAndVersionOrResponse($id, $versionId);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        ['board' => $board, 'version' => $version] = $resolved;

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload) || !is_array($payload['metrics'] ?? null)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_METRICS_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $selectedMetrics = [];
        $parentGraph = [];
        $position = 1;
        foreach ($payload['metrics'] as $entry) {
            if (!is_array($entry)) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_METRICS_INVALID], Response::HTTP_BAD_REQUEST);
            }
            $metricId = (int) ($entry['metricId'] ?? 0);
            if ($metricId <= 0) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_METRICS_INVALID], Response::HTTP_BAD_REQUEST);
            }
            if (isset($selectedMetrics[$metricId])) {
                continue;
            }
            $parentMetricId = isset($entry['parentMetricId']) && $entry['parentMetricId'] !== null
                ? (int) $entry['parentMetricId']
                : 0;
            $selectedMetrics[$metricId] = [
                'enabled' => '1',
                'position' => (int) ($entry['position'] ?? $position),
                'is_required' => !empty($entry['isRequired']) ? '1' : '',
                'parent_metric_id' => $parentMetricId > 0 ? (string) $parentMetricId : '',
            ];
            $parentGraph[$metricId] = $parentMetricId > 0 ? $parentMetricId : null;
            ++$position;
        }

        if ($this->hasParentCycle($parentGraph)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_METRICS_INVALID], Response::HTTP_BAD_REQUEST);
        }

        try {
            $allMetrics = $this->metricRepository->findAll();
            $this->em->wrapInTransaction(function () use ($version, $selectedMetrics, $allMetrics): void {
                // Сбрасываем parent_id в БД до syncVersionMetrics, чтобы совместное удаление родителя и потомка не падало по FK
                $this->em->createQueryBuilder()
                    ->update(AnalyticsBoardVersionMetric::class, 'bvm')
                    ->set('bvm.parent', ':null')
                    ->where('bvm.boardVersion = :version')
                    ->setParameter('null', null)
                    ->setParameter('version', $version)
                    ->getQuery()
                    ->execute();

                $this->boardService->syncVersionMetrics($version, $selectedMetrics, $allMetrics);
            });
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $this->em->refresh($version);

        return $this->json($this->buildVersionEditorPayload($board, $version));
    }

    private function findBoardOrResponse(int $id): AnalyticsBoard|JsonResponse
    {
        $board = $this->boardService->findById($id);

        return $board ?? $this->json(['error' => SpaApiError::ANALYTICS_BOARD_NOT_FOUND], Response::HTTP_NOT_FOUND);
    }

    /** @return array{board: AnalyticsBoard, version: AnalyticsBoardVersion}|JsonResponse */
    private function findBoardAndVersionOrResponse(int $id, int $versionId): array|JsonResponse
    {
        $board = $this->findBoardOrResponse($id);
        if ($board instanceof JsonResponse) {
            return $board;
        }

        $version = $this->findBoardVersion($board, $versionId);
        if (!$version) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_VERSION_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return ['board' => $board, 'version' => $version];
    }

    /** @param array<int, int|null> $parentGraph */
    private function hasParentCycle(array $parentGraph): bool
    {
        foreach (array_keys($parentGraph) as $startId) {
            $seen = [$startId => true];
            $cursor = $parentGraph[$startId];
            while ($cursor !== null && array_key_exists($cursor, $parentGraph)) {
                if (isset($seen[$cursor])) {
                    return true;
                }
                $seen[$cursor] = true;
                $cursor = $parentGraph[$cursor];
            }
        }

        return false;
    }

    /**
     * @return array{
     *     name: string,
     *     description: ?string,
     *     category: AnalyticsCategory,
     *     periodType: AnalyticsPeriodType,
     *     belongsToRole: ?Role
     * }|JsonResponse
     */
    private function parseBoardPayload(Request $request): array|JsonResponse
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $name = is_scalar($payload['name'] ?? null) ? trim((string) $payload['name']) : '';
        if ($name === '' || mb_strlen($name) > 255) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        $description = is_scalar($payload['description'] ?? null) ? trim((string) $payload['description']) : null;
        if ($description === '') {
            $description = null;
        }

        $categoryRaw = is_scalar($payload['category'] ?? null) ? trim((string) $payload['category']) : '';
        $category = AnalyticsCategory::tryFrom($categoryRaw);
        if ($category === null) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_CATEGORY_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $periodTypeRaw = is_scalar($payload['periodType'] ?? null) ? trim((string) $payload['periodType']) : 'weekly';
        $periodType = AnalyticsPeriodType::tryFrom($periodTypeRaw);
        if ($periodType === null) {
            return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_PERIOD_TYPE_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $belongsToRole = null;
        $roleIdRaw = $payload['belongsToRoleId'] ?? null;
        if ($roleIdRaw !== null && $roleIdRaw !== '') {
            $roleId = filter_var($roleIdRaw, \FILTER_VALIDATE_INT);
            if ($roleId === false || $roleId <= 0) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_ROLE_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }
            $belongsToRole = $this->roleRepository->find($roleId);
            if (!$belongsToRole instanceof Role) {
                return $this->json(['error' => SpaApiError::ANALYTICS_BOARD_ROLE_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }
        }

        return [
            'name' => $name,
            'description' => $description,
            'category' => $category,
            'periodType' => $periodType,
            'belongsToRole' => $belongsToRole,
        ];
    }

    private function findBoardVersion(AnalyticsBoard $board, int $versionId): ?AnalyticsBoardVersion
    {
        foreach ($board->getBoardVersions() as $version) {
            if ($version->getId() === $versionId) {
                return $version;
            }
        }

        return null;
    }

    /** @return array<int, int> versionId => reportsCount */
    private function countReportsByVersion(?AnalyticsBoard $board = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('IDENTITY(r.boardVersion) AS versionId, COUNT(r.id) AS cnt')
            ->from(AnalyticsReport::class, 'r')
            ->groupBy('r.boardVersion');

        if ($board !== null) {
            $qb->andWhere('r.board = :board')->setParameter('board', $board);
        }

        $counts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(int) $row['versionId']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /** @return array<int, int> versionId => metricsCount */
    private function countMetricsByVersion(?AnalyticsBoard $board = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('IDENTITY(bvm.boardVersion) AS versionId, COUNT(bvm.id) AS cnt')
            ->from(AnalyticsBoardVersionMetric::class, 'bvm')
            ->groupBy('bvm.boardVersion');

        if ($board !== null) {
            $qb->join('bvm.boardVersion', 'bv')
                ->andWhere('bv.board = :board')
                ->setParameter('board', $board);
        }

        $counts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(int) $row['versionId']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /** @return array<int, true> versionMetricId => true */
    private function findVersionMetricIdsWithValues(AnalyticsBoardVersion $version): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(rv.boardVersionMetric) AS vmId')
            ->from(AnalyticsReportValue::class, 'rv')
            ->join('rv.boardVersionMetric', 'bvm')
            ->andWhere('bvm.boardVersion = :version')
            ->setParameter('version', $version)
            ->getQuery()
            ->getArrayResult();

        $used = [];
        foreach ($rows as $row) {
            $used[(int) $row['vmId']] = true;
        }

        return $used;
    }

    /**
     * @param array<int, int> $reportCounts
     * @param array<int, int> $metricCounts
     * @return array<string, mixed>
     */
    private function formatBoard(AnalyticsBoard $board, array $reportCounts, array $metricCounts): array
    {
        $versions = $board->getBoardVersions()->toArray();
        usort(
            $versions,
            static fn (AnalyticsBoardVersion $a, AnalyticsBoardVersion $b): int => $b->getVersionNumber() <=> $a->getVersionNumber(),
        );

        $hasAnyReports = false;
        $hasAnyMetrics = false;
        foreach ($versions as $version) {
            $vid = $version->getId();
            if ($vid !== null && ($reportCounts[$vid] ?? 0) > 0) {
                $hasAnyReports = true;
            }
            if ($vid !== null && ($metricCounts[$vid] ?? 0) > 0) {
                $hasAnyMetrics = true;
            }
        }

        $role = $board->getBelongsToRole();

        return [
            'id' => $board->getId(),
            'name' => (string) $board->getName(),
            'description' => $board->getDescription(),
            'category' => $board->getCategory()->value,
            'categoryLabel' => $board->getCategory()->label(),
            'periodType' => $board->getPeriodType()->value,
            'periodTypeLabel' => $board->getPeriodType()->label(),
            'belongsToRole' => $role ? [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'label' => $role->getLabel() ?: $role->getName(),
            ] : null,
            'activeVersionId' => $board->getActiveVersion()?->getId(),
            'canChangeCategory' => !$hasAnyMetrics && !$hasAnyReports,
            'canChangePeriodType' => !$hasAnyReports,
            'versions' => array_map(
                fn (AnalyticsBoardVersion $version): array => $this->formatVersion($board, $version, $reportCounts, $metricCounts),
                $versions,
            ),
            'createdAt' => $board->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updatedAt' => $board->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param array<int, int> $reportCounts
     * @param array<int, int> $metricCounts
     * @return array<string, mixed>
     */
    private function formatVersion(
        AnalyticsBoard $board,
        AnalyticsBoardVersion $version,
        array $reportCounts,
        array $metricCounts,
    ): array {
        $vid = (int) $version->getId();
        $isActive = $board->getActiveVersion()?->getId() === $version->getId();
        $reportsCount = $reportCounts[$vid] ?? 0;

        return [
            'id' => $vid,
            'versionNumber' => $version->getVersionNumber(),
            'isActive' => $isActive,
            'metricsCount' => $metricCounts[$vid] ?? 0,
            'reportsCount' => $reportsCount,
            'canDelete' => !$isActive && $reportsCount === 0,
            'createdAt' => $version->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updatedAt' => $version->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function buildVersionEditorPayload(AnalyticsBoard $board, AnalyticsBoardVersion $version): array
    {
        $usedVmIds = $this->findVersionMetricIdsWithValues($version);

        $selectedEntries = [];
        $selectedMetricIds = [];
        foreach ($version->getVersionMetrics() as $vm) {
            $metric = $vm->getMetric();
            $metricId = $metric?->getId();
            if (!$metric || $metricId === null) {
                continue;
            }
            $selectedMetricIds[$metricId] = true;
            $selectedEntries[] = [
                'metric' => $metric,
                'versionMetricId' => $vm->getId(),
                'hasReportValues' => isset($usedVmIds[(int) $vm->getId()]),
                'data' => [
                    'position' => $vm->getPosition(),
                    'is_required' => $vm->isRequired(),
                    'parent_metric_id' => $vm->getParent()?->getMetric()?->getId(),
                ],
            ];
        }

        $flattened = $this->metricTreeBuilder->flatten($selectedEntries);
        $selectedMetrics = array_map(
            static function (array $entry): array {
                /** @var AnalyticsMetric $metric */
                $metric = $entry['metric'];
                $category = $metric->getCategory();

                return [
                    'versionMetricId' => $entry['versionMetricId'],
                    'metricId' => $metric->getId(),
                    'businessKey' => (string) $metric->getBusinessKey(),
                    'name' => (string) $metric->getName(),
                    'unit' => (string) $metric->getUnit(),
                    'type' => (string) $metric->getType(),
                    'category' => $category?->value,
                    'categoryLabel' => $category?->label(),
                    'isActive' => $metric->isActive(),
                    'position' => (int) $entry['data']['position'],
                    'isRequired' => (bool) $entry['data']['is_required'],
                    'parentMetricId' => $entry['data']['parent_metric_id'],
                    'depth' => (int) $entry['depth'],
                    'hasReportValues' => (bool) $entry['hasReportValues'],
                ];
            },
            $flattened,
        );

        $categoryMetrics = $this->metricRepository->findBy(
            ['category' => $board->getCategory()],
            ['id' => 'ASC'],
        );
        $availableMetrics = [];
        foreach ($categoryMetrics as $metric) {
            $metricId = $metric->getId();
            if ($metricId === null || isset($selectedMetricIds[$metricId])) {
                continue;
            }
            $category = $metric->getCategory();
            $availableMetrics[] = [
                'metricId' => $metricId,
                'businessKey' => (string) $metric->getBusinessKey(),
                'name' => (string) $metric->getName(),
                'unit' => (string) $metric->getUnit(),
                'type' => (string) $metric->getType(),
                'category' => $category?->value,
                'categoryLabel' => $category?->label(),
                'isActive' => $metric->isActive(),
            ];
        }

        return [
            'board' => [
                'id' => $board->getId(),
                'name' => (string) $board->getName(),
                'category' => $board->getCategory()->value,
                'categoryLabel' => $board->getCategory()->label(),
                'periodType' => $board->getPeriodType()->value,
                'periodTypeLabel' => $board->getPeriodType()->label(),
            ],
            'version' => [
                'id' => $version->getId(),
                'versionNumber' => $version->getVersionNumber(),
                'isActive' => $board->getActiveVersion()?->getId() === $version->getId(),
                'createdAt' => $version->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'updatedAt' => $version->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
            ],
            'selectedMetrics' => $selectedMetrics,
            'availableMetrics' => $availableMetrics,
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
            'periodTypes' => array_map(
                static fn (AnalyticsPeriodType $p): array => ['value' => $p->value, 'label' => $p->label()],
                AnalyticsPeriodType::cases(),
            ),
            'roles' => array_map(
                static fn (Role $role): array => [
                    'id' => $role->getId(),
                    'name' => $role->getName(),
                    'label' => $role->getLabel() ?: $role->getName(),
                ],
                $this->roleRepository->findAllExceptAdmin(),
            ),
        ];
    }
}
