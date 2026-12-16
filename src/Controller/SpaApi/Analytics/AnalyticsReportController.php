<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Analytics;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Analytics\AnalyticsBoard;
use App\Entity\Analytics\AnalyticsBoardVersion;
use App\Entity\Analytics\AnalyticsBoardVersionMetric;
use App\Entity\Analytics\AnalyticsOrganizationBoard;
use App\Entity\Analytics\AnalyticsPeriod;
use App\Entity\Analytics\AnalyticsReport;
use App\Entity\Organization\AbstractOrganization;
use App\Entity\User\User;
use App\Enum\Analytics\AnalyticsReportStatus;
use App\Repository\Analytics\AnalyticsReportRepository;
use App\Service\Analytics\ApproveReportService;
use App\Service\Analytics\CreateReportService;
use App\Service\Analytics\FillReportValueService;
use App\Service\Analytics\RecalculateAggregatesService;
use App\Service\Analytics\VersionMetricTreeBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/spa/api/analytics/reports')]
#[IsGranted('ROLE_USER')]
final class AnalyticsReportController extends AbstractController
{
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE = 100;
    private const NUMERIC_METRIC_TYPES = ['number', 'currency', 'distance', 'liters', 'count'];
    private const DECIMAL_REGEX = '/^[+-]?\d{1,16}(\.\d+)?$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsReportRepository $reportRepository,
        private readonly CreateReportService $reportService,
        private readonly FillReportValueService $fillService,
        private readonly ApproveReportService $approveService,
        private readonly RecalculateAggregatesService $recalculateService,
        private readonly VersionMetricTreeBuilder $metricTreeBuilder,
    ) {
    }

    #[Route('', name: 'spa_api_analytics_reports_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $page = max(1, $request->query->getInt('page', 1));
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $request->query->getInt('page_size', self::DEFAULT_PAGE_SIZE)));

        $isAdmin = $this->hasAnalyticsFullAccess();
        if (!$user->getOrganization() && !$isAdmin) {
            return $this->emptyListResponse(false, $pageSize);
        }

        $roleIds = $isAdmin ? null : $this->resolveUserRoleIds($user);
        if ($roleIds === []) {
            return $this->emptyListResponse(true, $pageSize);
        }

        $boardId = $request->query->getInt('board_id', 0);
        $organizationId = $request->query->getInt('organization_id', 0);
        $status = AnalyticsReportStatus::tryFrom(trim((string) $request->query->get('status', '')));

        $countQb = $this->createScopedListQueryBuilder($roleIds);
        $this->applyListFilters($countQb, $boardId, $organizationId, $status);
        $totalItems = (int) $countQb->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();

        $totalPages = max(1, (int) ceil($totalItems / $pageSize));
        $page = min($page, $totalPages);

        $items = [];
        if ($totalItems > 0) {
            $listQb = $this->createScopedListQueryBuilder($roleIds)
                ->addSelect('cb', 'ab', 'b', 'bv', 'p', 'o')
                ->join('r.createdBy', 'cb')
                ->leftJoin('r.approvedBy', 'ab')
                ->join('r.boardVersion', 'bv')
                ->leftJoin('r.period', 'p')
                ->orderBy('r.createdAt', 'DESC')
                ->addOrderBy('r.id', 'DESC')
                ->setFirstResult(($page - 1) * $pageSize)
                ->setMaxResults($pageSize);

            $this->applyListFilters($listQb, $boardId, $organizationId, $status);

            /** @var AnalyticsReport[] $reports */
            $reports = $listQb->getQuery()->getResult();
            $items = array_map(
                fn (AnalyticsReport $report): array => $this->formatReportListItem($report, $user),
                $reports,
            );
        }

        return $this->json([
            'hasOrganization' => true,
            'items' => $items,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_items' => $totalItems,
                'items_per_page' => $pageSize,
            ],
            'filters' => $this->buildListFilterOptions($roleIds),
        ]);
    }

    #[Route('/available-boards', name: 'spa_api_analytics_reports_available_boards', methods: ['GET'])]
    public function availableBoards(#[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        if (!$this->hasAnalyticsFullAccess() && !$user->getOrganization()) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_ORGANIZATION_REQUIRED], Response::HTTP_FORBIDDEN);
        }

        $items = [];
        foreach ($this->getAvailableBoardsForUser($user) as $orgBoard) {
            $board = $orgBoard->getBoard();
            $org = $orgBoard->getOrganization();
            $activeVersion = $board?->getActiveVersion();
            if (!$board || !$org || !$activeVersion) {
                continue;
            }

            $items[] = [
                'id' => $orgBoard->getId(),
                'boardId' => $board->getId(),
                'boardName' => $board->getName(),
                'organizationId' => $org->getId(),
                'organizationName' => $org->getName(),
                'isRequired' => $orgBoard->isRequired(),
                'versionNumber' => $activeVersion->getVersionNumber(),
                'periodType' => $board->getPeriodType()->value,
                'periodTypeLabel' => $board->getPeriodType()->label(),
            ];
        }

        return $this->json(['items' => $items]);
    }

    #[Route('/boards/{boardId}/template', name: 'spa_api_analytics_reports_board_template', requirements: ['boardId' => '\d+'], methods: ['GET'])]
    public function boardTemplate(int $boardId, #[CurrentUser] ?User $user): JsonResponse
    {
        $resolved = $this->resolveBoardForCreate($boardId, $this->requireUser($user));
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['board' => $board, 'org' => $ownerOrganization, 'version' => $activeVersion] = $resolved;
        $currentPeriod = $this->reportService->findCurrentPeriodForBoard($board);

        return $this->json([
            'board' => $this->formatBoard($board),
            'boardVersion' => [
                'id' => $activeVersion->getId(),
                'versionNumber' => $activeVersion->getVersionNumber(),
            ],
            'ownerOrganization' => [
                'id' => $ownerOrganization->getId(),
                'name' => $ownerOrganization->getName(),
            ],
            'currentPeriod' => $currentPeriod ? $this->formatPeriod($currentPeriod) : null,
            'currentPeriodLabel' => $this->reportService->getCurrentPeriodDisplayLabel($board),
            'metrics' => $this->buildVersionMetricsPayload($activeVersion),
        ]);
    }

    #[Route('', name: 'spa_api_analytics_reports_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $payload = $this->decodeJson($request);
        if ($payload === null) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $boardId = (int) ($payload['boardId'] ?? 0);
        $resolved = $this->resolveBoardForCreate($boardId, $user);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['org' => $ownerOrganization, 'version' => $activeVersion] = $resolved;

        try {
            $values = $this->normalizeMetricValues($activeVersion, is_array($payload['values'] ?? null) ? $payload['values'] : [], false);
        } catch (\InvalidArgumentException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_INVALID_NUMBER], Response::HTTP_BAD_REQUEST);
        }
        $notes = $this->normalizeNotesPayload(is_array($payload['notes'] ?? null) ? $payload['notes'] : []);

        $hasAnyValue = array_any($values, static fn (string $val): bool => $val !== '');
        $hasAnyNotes = array_any($notes, fn (array $tree): bool => $this->notesTreeHasContent($tree));
        if (!$hasAnyValue && !$hasAnyNotes) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_EMPTY_PAYLOAD], Response::HTTP_BAD_REQUEST);
        }

        try {
            $report = $this->reportService->createReportForBoard($ownerOrganization, $boardId, $user);
            $this->fillService->fillValues($report, $values, $user, notes: $notes);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(
            ['id' => $report->getId(), 'report' => $this->formatReportListItem($report, $user)],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/{id}', name: 'spa_api_analytics_reports_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $report = $this->findVisibleReport($id, $user);
        if (!$report) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $canEdit = $this->canEditReport($user, $report);
        $data = $this->collectReportData($report);
        $boardVersion = $report->getBoardVersion();

        return $this->json([
            ...$this->formatReportListItem($report, $user),
            'boardVersion' => $boardVersion ? [
                'id' => $boardVersion->getId(),
                'versionNumber' => $boardVersion->getVersionNumber(),
            ] : null,
            'canChangePeriod' => $canEdit,
            'metrics' => $boardVersion ? $this->buildVersionMetricsPayload($boardVersion) : [],
            'values' => $data['values'] === [] ? new \stdClass() : $data['values'],
            'notes' => $data['notes'] === [] ? new \stdClass() : $data['notes'],
            'availablePeriods' => $request->query->getBoolean('include_periods') && $canEdit
                ? $this->buildAvailablePeriodsForReport($report)
                : [],
        ]);
    }

    #[Route('/{id}', name: 'spa_api_analytics_reports_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function update(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $report = $this->findVisibleReport($id, $user);
        if (!$report) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canEditReport($user, $report)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_EDIT_FORBIDDEN], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJson($request);
        if ($payload === null) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $boardVersion = $report->getBoardVersion();
        if (!$boardVersion) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        try {
            $values = $this->normalizeMetricValues($boardVersion, is_array($payload['values'] ?? null) ? $payload['values'] : [], true);
        } catch (\InvalidArgumentException) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_INVALID_NUMBER], Response::HTTP_BAD_REQUEST);
        }
        $notes = $this->normalizeNotesPayload(is_array($payload['notes'] ?? null) ? $payload['notes'] : []);

        $isAdmin = $this->hasAnalyticsFullAccess();
        $wasConfirmed = $report->getStatus() === AnalyticsReportStatus::Confirmed;

        try {
            if ($wasConfirmed) {
                $report->setStatus(AnalyticsReportStatus::Draft);
                $report->setApprovedBy(null);
                $report->setApprovedAt(null);
            }

            $this->fillService->fillValues($report, $values, $user, $isAdmin, $notes);

            $recalculated = false;
            if ($isAdmin && $wasConfirmed && $report->getPeriod() && $report->getOrganization()) {
                $this->recalculateService->recalculateForScope($report->getPeriod(), $report->getOrganization());
                $recalculated = true;
            }
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'report' => $this->formatReportListItem($report, $user),
            'recalculated' => $recalculated,
        ]);
    }

    #[Route('/{id}/period', name: 'spa_api_analytics_reports_change_period', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function changePeriod(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $report = $this->findVisibleReport($id, $user);
        if (!$report) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canEditReport($user, $report)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_CHANGE_FORBIDDEN], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJson($request);
        if ($payload === null) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $newPeriodId = (int) ($payload['periodId'] ?? 0);
        if ($newPeriodId <= 0) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        $oldPeriod = $report->getPeriod();
        if ($oldPeriod?->getId() === $newPeriodId) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_SAME], Response::HTTP_BAD_REQUEST);
        }

        $newPeriod = $this->em->getRepository(AnalyticsPeriod::class)->find($newPeriodId);
        if (!$newPeriod) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        if ($report->getBoard() && $newPeriod->getType() !== $report->getBoard()->getPeriodType()) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_TYPE_MISMATCH], Response::HTTP_BAD_REQUEST);
        }

        $duplicate = $this->reportRepository->findOneBy([
            'organization' => $report->getOrganization(),
            'board' => $report->getBoard(),
            'period' => $newPeriod,
        ]);
        if ($duplicate && $duplicate->getId() !== $report->getId()) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_PERIOD_DUPLICATE], Response::HTTP_CONFLICT);
        }

        $report->setPeriod($newPeriod);
        $this->em->flush();

        $recalculated = false;
        if ($report->getStatus() === AnalyticsReportStatus::Confirmed && $report->getOrganization()) {
            if ($oldPeriod) {
                $this->recalculateService->recalculateForScope($oldPeriod, $report->getOrganization());
            }
            $this->recalculateService->recalculateForScope($newPeriod, $report->getOrganization());
            $recalculated = true;
        }

        return $this->json([
            'period' => $this->formatPeriod($newPeriod),
            'availablePeriods' => $this->buildAvailablePeriodsForReport($report),
            'recalculated' => $recalculated,
        ]);
    }

    #[Route('/{id}/confirm', name: 'spa_api_analytics_reports_confirm', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function confirm(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $report = $this->findVisibleReport($id, $user);
        if (!$report) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canConfirmReport($user, $report)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_CONFIRM_FORBIDDEN], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->approveService->confirm($report, $user);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['report' => $this->formatReportListItem($report, $user)]);
    }

    #[Route('/{id}', name: 'spa_api_analytics_reports_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->requireUser($user);
        $report = $this->findVisibleReport($id, $user);
        if (!$report) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canDeleteReport($user, $report)) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_DELETE_FORBIDDEN], Response::HTTP_FORBIDDEN);
        }

        $wasConfirmed = $report->getStatus() === AnalyticsReportStatus::Confirmed;
        $reportPeriod = $report->getPeriod();
        $reportOrganization = $report->getOrganization();

        $this->em->remove($report);
        $this->em->flush();

        $recalculated = false;
        if ($wasConfirmed && $reportPeriod && $reportOrganization) {
            $this->recalculateService->recalculateForScope($reportPeriod, $reportOrganization);
            $recalculated = true;
        }

        return $this->json(['deleted' => true, 'recalculated' => $recalculated]);
    }

    #[Route('/{id}/export-excel', name: 'spa_api_analytics_reports_export_excel', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function exportExcel(int $id, #[CurrentUser] ?User $user): Response
    {
        $report = $this->findVisibleReport($id, $this->requireUser($user));
        $boardVersion = $report?->getBoardVersion();
        if (!$report || !$boardVersion) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        ['values' => $currentValues, 'notes' => $currentNotes] = $this->collectReportData($report);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Отчёт');

        $sheet->setCellValue('A1', sprintf(
            '%s — %s (v%s)',
            $report->getBoard()?->getName() ?? '',
            $report->getPeriod()?->getHumanLabel() ?? '—',
            $boardVersion->getVersionNumber(),
        ));
        $sheet->mergeCells('A1:C1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $sheet->fromArray(['Метрика', 'Ед. изм.', 'Значение'], null, 'A3');
        $sheet->getStyle('A3:C3')->getFont()->setBold(true);
        $sheet->getStyle('A3:C3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E9ECEF');

        $row = 4;
        foreach ($this->buildVersionMetricsFlat($boardVersion) as $entry) {
            /** @var AnalyticsBoardVersionMetric $vm */
            $vm = $entry['versionMetric'];
            $metric = $entry['metric'];
            $depth = (int) ($entry['depth'] ?? 0);
            $vmId = (int) $vm->getId();

            $value = $currentValues[$vmId] ?? '';
            $type = (string) $metric->getType();

            $isNumericValue = false;
            if ($type === 'bool') {
                $displayValue = $value === '1' ? 'Да' : ($value === '0' ? 'Нет' : '—');
            } elseif ($value === '') {
                $displayValue = '—';
            } elseif (in_array($type, self::NUMERIC_METRIC_TYPES, true) && is_numeric($value)) {
                $displayValue = $this->normalizeDecimalString($value);
                $isNumericValue = true;
            } else {
                $displayValue = $value;
            }

            $name = (string) $metric->getName() . ($vm->isRequired() ? ' *' : '');
            if ($depth > 0) {
                $name = str_repeat('    ', $depth) . '└ ' . $name;
            }

            $sheet->setCellValueExplicit('A' . $row, $name, DataType::TYPE_STRING);
            $sheet->getStyle('A' . $row)->getAlignment()->setIndent($depth);
            $sheet->setCellValue('B' . $row, (string) $metric->getUnit());
            $sheet->setCellValueExplicit('C' . $row, $displayValue, $isNumericValue ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            ++$row;

            if (!empty($currentNotes[$vmId])) {
                $row = $this->writeNotesRows($sheet, $currentNotes[$vmId], $row, $depth + 1);
            }
        }

        foreach (['A' => 60, 'B' => 14, 'C' => 30] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $response = new StreamedResponse(static function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('report_%d.xlsx', $id)));
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    private function requireUser(?User $user): User
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(Request $request): ?array
    {
        $payload = json_decode((string) $request->getContent(), true);

        return is_array($payload) ? $payload : null;
    }

    private function findVisibleReport(int $id, User $user): ?AnalyticsReport
    {
        $report = $this->reportService->findById($id);

        return $report && $this->canViewReport($user, $report) ? $report : null;
    }

    /**
     * @return array{board: AnalyticsBoard, org: AbstractOrganization, version: AnalyticsBoardVersion}|JsonResponse
     */
    private function resolveBoardForCreate(int $boardId, User $user): array|JsonResponse
    {
        if (!$this->hasAnalyticsFullAccess() && !$user->getOrganization()) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_ORGANIZATION_REQUIRED], Response::HTTP_FORBIDDEN);
        }

        $availableBoardMap = $this->getAvailableBoardMapForUser($user);
        $orgBoard = $boardId > 0 ? ($availableBoardMap[$boardId] ?? null) : null;
        $board = $orgBoard?->getBoard();
        $org = $orgBoard?->getOrganization();
        $version = $board?->getActiveVersion();

        if (!$board || !$org || !$version) {
            return $this->json(['error' => SpaApiError::ANALYTICS_REPORT_BOARD_NOT_AVAILABLE], Response::HTTP_NOT_FOUND);
        }

        return ['board' => $board, 'org' => $org, 'version' => $version];
    }

    private function emptyListResponse(bool $hasOrganization, int $pageSize): JsonResponse
    {
        return $this->json([
            'hasOrganization' => $hasOrganization,
            'items' => [],
            'pagination' => [
                'current_page' => 1,
                'total_pages' => 1,
                'total_items' => 0,
                'items_per_page' => $pageSize,
            ],
            'filters' => [
                'boards' => [],
                'organizations' => [],
            ],
        ]);
    }

    private function hasAnalyticsFullAccess(): bool
    {
        return $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_ANALYTIC');
    }

    /** @return int[] */
    private function resolveUserRoleIds(User $user): array
    {
        $ids = [];
        foreach ($user->getRolesRel() as $userRole) {
            $roleId = $userRole->getRole()?->getId();
            if ($roleId !== null) {
                $ids[] = $roleId;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return int[] */
    private function getOrganizationHierarchyIds(AbstractOrganization $organization): array
    {
        $ids = [];
        $current = $organization;
        while ($current !== null && count($ids) < 20) {
            $id = $current->getId();
            if ($id === null || in_array($id, $ids, true)) {
                break;
            }
            $ids[] = $id;
            $current = $current->getParent();
        }

        return $ids;
    }

    private function canViewReport(User $user, AnalyticsReport $report): bool
    {
        if ($this->hasAnalyticsFullAccess()) {
            return true;
        }

        $boardRoleId = $report->getBoard()?->getBelongsToRole()?->getId();

        return $boardRoleId !== null && in_array($boardRoleId, $this->resolveUserRoleIds($user), true);
    }

    private function canEditReport(User $user, AnalyticsReport $report): bool
    {
        if ($this->hasAnalyticsFullAccess()) {
            return true;
        }

        return $report->getStatus() !== AnalyticsReportStatus::Confirmed
            && $this->canViewReport($user, $report)
            && $report->getCreatedBy()?->getId() === $user->getId();
    }

    private function canConfirmReport(User $user, AnalyticsReport $report): bool
    {
        return $report->getStatus() === AnalyticsReportStatus::Draft && $this->canEditReport($user, $report);
    }

    private function canDeleteReport(User $user, AnalyticsReport $report): bool
    {
        if ($this->hasAnalyticsFullAccess()) {
            return true;
        }

        $userOrg = $user->getOrganization();
        $reportOrgId = $report->getOrganization()?->getId();

        return $this->canEditReport($user, $report)
            && $userOrg !== null
            && $reportOrgId !== null
            && in_array($reportOrgId, $this->getOrganizationHierarchyIds($userOrg), true);
    }

    /** @param int[]|null $roleIds */
    private function createScopedListQueryBuilder(?array $roleIds): QueryBuilder
    {
        $qb = $this->reportRepository->createQueryBuilder('r')
            ->join('r.board', 'b')
            ->join('r.organization', 'o');

        if ($roleIds !== null) {
            $qb->join('b.belongsToRole', 'boardRole')
                ->andWhere('boardRole.id IN (:roleIds)')
                ->setParameter('roleIds', $roleIds);
        }

        return $qb;
    }

    private function applyListFilters(QueryBuilder $qb, int $boardId, int $organizationId, ?AnalyticsReportStatus $status): void
    {
        if ($boardId > 0) {
            $qb->andWhere('b.id = :boardId')->setParameter('boardId', $boardId);
        }
        if ($organizationId > 0) {
            $qb->andWhere('o.id = :organizationId')->setParameter('organizationId', $organizationId);
        }
        if ($status !== null) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }
    }

    /**
     * @param int[]|null $roleIds
     * @return array{boards: list<array{id: int, name: string}>, organizations: list<array{id: int, name: string}>}
     */
    private function buildListFilterOptions(?array $roleIds): array
    {
        $mapRow = static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']];

        $boards = $this->createScopedListQueryBuilder($roleIds)
            ->select('DISTINCT b.id AS id, b.name AS name')
            ->orderBy('b.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $orgs = $this->createScopedListQueryBuilder($roleIds)
            ->select('DISTINCT o.id AS id, o.name AS name')
            ->orderBy('o.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return [
            'boards' => array_map($mapRow, $boards),
            'organizations' => array_map($mapRow, $orgs),
        ];
    }

    /** @return AnalyticsOrganizationBoard[] */
    private function getAvailableBoardsForUser(User $user): array
    {
        if ($this->hasAnalyticsFullAccess()) {
            return array_values(array_filter(
                $this->em->getRepository(AnalyticsOrganizationBoard::class)->findAll(),
                static fn (AnalyticsOrganizationBoard $ob): bool => $ob->getBoard()?->getActiveVersion() !== null,
            ));
        }

        return array_values($this->getAvailableBoardMapForUser($user));
    }

    /** @return array<int, AnalyticsOrganizationBoard> key = board_id */
    private function getAvailableBoardMapForUser(User $user): array
    {
        if ($this->hasAnalyticsFullAccess()) {
            $map = [];
            foreach ($this->getAvailableBoardsForUser($user) as $orgBoard) {
                $boardId = $orgBoard->getBoard()?->getId();
                if ($boardId !== null) {
                    $map[$boardId] = $orgBoard;
                }
            }

            return $map;
        }

        $organization = $user->getOrganization();
        $roleIds = $this->resolveUserRoleIds($user);
        if (!$organization || $roleIds === []) {
            return [];
        }

        $orgIds = $this->getOrganizationHierarchyIds($organization);
        $orgBoards = $this->em->getRepository(AnalyticsOrganizationBoard::class)->createQueryBuilder('ob')
            ->join('ob.organization', 'o')
            ->andWhere('o.id IN (:orgIds)')
            ->setParameter('orgIds', $orgIds)
            ->orderBy('ob.id', 'DESC')
            ->getQuery()
            ->getResult();

        $availableBoardMap = [];
        $orgRank = array_flip($orgIds);
        foreach ($orgBoards as $orgBoard) {
            $board = $orgBoard->getBoard();
            $boardIdKey = $board?->getId();
            $ownerOrgId = $orgBoard->getOrganization()?->getId();
            $boardRoleId = $board?->getBelongsToRole()?->getId();
            if (
                $board?->getActiveVersion() === null
                || $boardIdKey === null
                || $ownerOrgId === null
                || $boardRoleId === null
                || !in_array($boardRoleId, $roleIds, true)
            ) {
                continue;
            }

            $rank = $orgRank[$ownerOrgId] ?? PHP_INT_MAX;
            if (!isset($availableBoardMap[$boardIdKey]) || $rank < $availableBoardMap[$boardIdKey]['rank']) {
                $availableBoardMap[$boardIdKey] = ['rank' => $rank, 'orgBoard' => $orgBoard];
            }
        }

        return array_map(static fn (array $row): AnalyticsOrganizationBoard => $row['orgBoard'], $availableBoardMap);
    }

    /** @return list<array{metric: mixed, versionMetric: AnalyticsBoardVersionMetric, data: array<string, mixed>, depth: int}> */
    private function buildVersionMetricsFlat(AnalyticsBoardVersion $boardVersion): array
    {
        $entries = [];
        foreach ($boardVersion->getVersionMetrics() as $vm) {
            $metric = $vm->getMetric();
            if (!$metric || $metric->getId() === null) {
                continue;
            }
            $entries[] = [
                'metric' => $metric,
                'versionMetric' => $vm,
                'data' => [
                    'position' => $vm->getPosition(),
                    'is_required' => $vm->isRequired(),
                    'parent_metric_id' => $vm->getParent()?->getMetric()?->getId(),
                ],
            ];
        }

        return $this->metricTreeBuilder->flatten($entries);
    }

    /** @return list<array<string, mixed>> */
    private function buildVersionMetricsPayload(AnalyticsBoardVersion $boardVersion): array
    {
        return array_map(
            static function (array $entry): array {
                /** @var AnalyticsBoardVersionMetric $vm */
                $vm = $entry['versionMetric'];
                $metric = $entry['metric'];

                return [
                    'versionMetricId' => $vm->getId(),
                    'metricId' => $metric->getId(),
                    'name' => $metric->getName(),
                    'type' => (string) $metric->getType(),
                    'unit' => (string) $metric->getUnit(),
                    'isRequired' => $vm->isRequired(),
                    'depth' => (int) ($entry['depth'] ?? 0),
                ];
            },
            $this->buildVersionMetricsFlat($boardVersion),
        );
    }

    /** @return array{values: array<int, string>, notes: array<int, array<int, mixed>>} */
    private function collectReportData(AnalyticsReport $report): array
    {
        $values = [];
        $notes = [];
        foreach ($report->getValues() as $v) {
            $mid = $v->getBoardVersionMetric()?->getId();
            if ($mid === null) {
                continue;
            }
            if ($v->getValueNumber() !== null) {
                $values[$mid] = $this->normalizeDecimalString($v->getValueNumber());
            } elseif ($v->getValueText() !== null) {
                $values[$mid] = $v->getValueText();
            } elseif ($v->getValueBool() !== null) {
                $values[$mid] = $v->getValueBool() ? '1' : '0';
            }
            $json = $v->getValueJson();
            if (is_array($json) && $json !== []) {
                $notes[$mid] = $json;
            }
        }

        return ['values' => $values, 'notes' => $notes];
    }

    /** @return list<array<string, mixed>> */
    private function buildAvailablePeriodsForReport(AnalyticsReport $report): array
    {
        $board = $report->getBoard();
        if (!$board) {
            return [];
        }

        $takenPeriodIds = [];
        foreach ($this->reportRepository->findBy(['organization' => $report->getOrganization(), 'board' => $board]) as $taken) {
            $pid = $taken->getPeriod()?->getId();
            if ($pid !== null && $taken->getId() !== $report->getId()) {
                $takenPeriodIds[$pid] = true;
            }
        }

        return array_map(
            fn (AnalyticsPeriod $period): array => [
                ...$this->formatPeriod($period),
                'isTaken' => $period->getId() !== null && isset($takenPeriodIds[$period->getId()]),
            ],
            $this->reportService->getAvailablePeriodsForBoard($board),
        );
    }

    /** @return array<string, mixed> */
    private function formatReportListItem(AnalyticsReport $report, User $user): array
    {
        $board = $report->getBoard();
        $organization = $report->getOrganization();
        $period = $report->getPeriod();

        return [
            'id' => $report->getId(),
            'board' => $board ? $this->formatBoard($board) : null,
            'organization' => $organization ? ['id' => $organization->getId(), 'name' => $organization->getName()] : null,
            'period' => $period ? $this->formatPeriod($period) : null,
            'versionNumber' => $report->getBoardVersion()?->getVersionNumber(),
            'status' => $report->getStatus()?->value ?? AnalyticsReportStatus::Draft->value,
            'createdBy' => $this->formatUser($report->getCreatedBy()),
            'approvedBy' => $this->formatUser($report->getApprovedBy()),
            'approvedAt' => $report->getApprovedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $report->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updatedAt' => $report->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
            'canEdit' => $this->canEditReport($user, $report),
            'canConfirm' => $this->canConfirmReport($user, $report),
            'canDelete' => $this->canDeleteReport($user, $report),
        ];
    }

    /** @return array<string, mixed> */
    private function formatBoard(AnalyticsBoard $board): array
    {
        return [
            'id' => $board->getId(),
            'name' => $board->getName(),
            'periodType' => $board->getPeriodType()->value,
            'periodTypeLabel' => $board->getPeriodType()->label(),
        ];
    }

    /** @return array<string, mixed> */
    private function formatPeriod(AnalyticsPeriod $period): array
    {
        return [
            'id' => $period->getId(),
            'humanLabel' => $period->getHumanLabel(),
            'displayLabel' => $period->getDisplayLabel(),
            'startDate' => $period->getStartDate()->format('Y-m-d'),
            'endDate' => $period->getEndDate()->format('Y-m-d'),
        ];
    }

    /** @return array{id: int|null, fullName: string}|null */
    private function formatUser(?User $user): ?array
    {
        if (!$user) {
            return null;
        }

        $parts = array_filter(
            [$user->getLastname(), $user->getFirstname(), $user->getPatronymic()],
            static fn (?string $part): bool => $part !== null && trim($part) !== '',
        );

        return [
            'id' => $user->getId(),
            'fullName' => $parts !== [] ? implode(' ', $parts) : $user->getUserIdentifier(),
        ];
    }

    /**
     * @param array<int|string, mixed> $rawValues
     * @return array<int, string>
     */
    private function normalizeMetricValues(AnalyticsBoardVersion $boardVersion, array $rawValues, bool $includeMissing): array
    {
        $normalized = [];
        foreach ($boardVersion->getVersionMetrics() as $vm) {
            $vmId = $vm->getId();
            $metric = $vm->getMetric();
            if ($vmId === null || $metric === null) {
                continue;
            }

            $key = array_key_exists($vmId, $rawValues) ? $vmId : (array_key_exists((string) $vmId, $rawValues) ? (string) $vmId : null);
            if ($key === null) {
                if ($includeMissing) {
                    $normalized[$vmId] = '';
                }
                continue;
            }

            $raw = $rawValues[$key];
            $type = (string) $metric->getType();

            if ($raw === null || $raw === '') {
                $normalized[$vmId] = '';
                continue;
            }

            if ($type === 'bool') {
                $normalized[$vmId] = match (true) {
                    $raw === true || $raw === 1 || $raw === '1' => '1',
                    $raw === false || $raw === 0 || $raw === '0' => '0',
                    default => '',
                };
                continue;
            }

            $str = is_scalar($raw) ? trim((string) $raw) : '';
            if ($str === '') {
                $normalized[$vmId] = '';
                continue;
            }

            if (in_array($type, self::NUMERIC_METRIC_TYPES, true)) {
                $numeric = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $str);
                if (preg_match(self::DECIMAL_REGEX, $numeric) !== 1) {
                    throw new \InvalidArgumentException('Invalid numeric metric value.');
                }
                $normalized[$vmId] = $numeric;
            } else {
                $normalized[$vmId] = $str;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $rawNotes
     * @return array<int, array<int, mixed>>
     */
    private function normalizeNotesPayload(array $rawNotes): array
    {
        $normalized = [];
        foreach ($rawNotes as $metricIdRaw => $treeRaw) {
            $metricId = (int) $metricIdRaw;
            if ($metricId > 0 && is_array($treeRaw)) {
                $normalized[$metricId] = $treeRaw;
            }
        }

        return $normalized;
    }

    /** @param array<int, mixed> $nodes */
    private function notesTreeHasContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = is_scalar($node['key'] ?? null) ? trim((string) $node['key']) : '';
            $value = is_scalar($node['value'] ?? null) ? trim((string) $node['value']) : '';
            $children = $node['children'] ?? [];
            if ($key !== '' || $value !== '' || (is_array($children) && $this->notesTreeHasContent($children))) {
                return true;
            }
        }

        return false;
    }

    private function normalizeDecimalString(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** @param array<int, mixed> $nodes */
    private function writeNotesRows(Worksheet $sheet, array $nodes, int $row, int $indent): int
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $key = (string) ($node['key'] ?? '');
            $value = (string) ($node['value'] ?? '');
            $children = $node['children'] ?? [];
            $text = $key . ($key !== '' && $value !== '' ? ' — ' : '') . $value;

            if ($text !== '') {
                $sheet->setCellValueExplicit('C' . $row, $text, DataType::TYPE_STRING);
                $sheet->getStyle('C' . $row)->getAlignment()->setIndent($indent);
                $sheet->getStyle('A' . $row . ':C' . $row)->getFont()->setItalic(true);
                ++$row;
            }
            if (is_array($children) && $children !== []) {
                $row = $this->writeNotesRows($sheet, $children, $row, $indent + 1);
            }
        }

        return $row;
    }
}
