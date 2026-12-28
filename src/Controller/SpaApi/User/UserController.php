<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\User;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\User\Role;
use App\Entity\User\User;
use App\Enum\User\UserRole;
use App\Enum\User\WorkerStatus;
use App\Repository\Organization\OrganizationRepository;
use App\Repository\User\RoleRepository;
use App\Repository\User\UserRepository;
use App\Service\User\UserAvatarStorageService;
use App\Service\User\UserAvatarUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/users')]
final class UserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly OrganizationRepository $organizationRepository,
        private readonly RoleRepository $roleRepository,
        private readonly UserAvatarUrlGenerator $avatarUrlGenerator,
        private readonly UserAvatarStorageService $avatarStorageService,
    ) {
    }

    #[Route('/roles', name: 'spa_api_users_roles_list', methods: ['GET'])]
    public function rolesList(): JsonResponse
    {
        $roles = $this->roleRepository->findAllExceptAdmin();

        return $this->json([
            'roles' => array_map(
                static function (Role $role): array {
                    $label = $role->getLabel();
                    if ($label === null || $label === '') {
                        $label = $role->getRole()?->getLabel() ?? $role->getName();
                    }

                    return [
                        'id' => $role->getId(),
                        'name' => $role->getName(),
                        'label' => $label,
                        'sortOrder' => $role->getSortOrder(),
                    ];
                },
                $roles,
            ),
        ]);
    }

    #[Route('', name: 'spa_api_users_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $search = trim((string) $request->query->get('search', ''));
        $pageSize = max(1, min(100, (int) $request->query->get('page_size', 10)));
        $organizationId = $request->query->getInt('organization_id') ?: null;
        $roleId = $this->isGranted('ROLE_ADMIN') ? ($request->query->getInt('role_id') ?: null) : null;
        $status = $request->query->get('status');
        if ($status === '') {
            $status = null;
        }

        $orderBy = (string) $request->query->get('order_by', 'lastname');
        $allowedOrderBy = ['lastname', 'created_at', 'last_seen_at'];
        if (!\in_array($orderBy, $allowedOrderBy, true)) {
            $orderBy = 'lastname';
        }

        $order = strtoupper((string) $request->query->get('order', 'ASC'));
        $order = $order === 'DESC' ? 'DESC' : 'ASC';

        $role = null;
        if ($roleId !== null && $roleId > 0) {
            $role = $this->roleRepository->find($roleId);
            if (!$role instanceof Role) {
                return $this->emptyListResponse($page, $pageSize);
            }
        }

        $organizationIds = null;
        if ($organizationId !== null && $organizationId > 0) {
            $organizationIds = $this->organizationRepository->findOrganizationWithChildrenIds($organizationId);
            if ($organizationIds === []) {
                return $this->emptyListResponse($page, $pageSize);
            }
        }

        $pagination = $this->findPaginated($page, $pageSize, $search, $organizationIds, $role, $status, $orderBy, $order);

        return $this->json([
            'users' => array_map(
                static function (User $user): array {
                    $workerStatus = $user->getWorkerStatus();
                    $organization = $user->getOrganization();

                    return [
                        'id' => $user->getId(),
                        'lastname' => $user->getLastname() ?? '-',
                        'firstname' => $user->getFirstname() ?? '-',
                        'patronymic' => $user->getPatronymic() ?? '-',
                        'login' => $user->getLogin(),
                        'phone' => $user->getPhone() ?? '-',
                        'profession' => $user->getProfession() ?? '-',
                        'status' => $workerStatus?->value,
                        'statusLabel' => $workerStatus?->getLabel() ?? '-',
                        'organization' => $organization !== null ? [
                            'id' => $organization->getId(),
                            'name' => $organization->getName(),
                            'fullName' => $organization->getFullName(),
                        ] : null,
                        'lastSeenAt' => $user->getLastSeenAt()?->format(\DateTimeInterface::ATOM),
                        'createdAt' => $user->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                    ];
                },
                $pagination['users'],
            ),
            'pagination' => [
                'current_page' => $pagination['page'],
                'total_pages' => $pagination['totalPages'],
                'total_items' => $pagination['total'],
                'items_per_page' => $pagination['limit'],
            ],
            'filters' => [
                'statusChoices' => WorkerStatus::getChoices(),
            ],
        ]);
    }

    #[Route('/{id}', name: 'spa_api_user_view', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function view(int $id, #[CurrentUser] ?User $currentUser): JsonResponse
    {
        if (!$this->canViewUserProfile($currentUser, $id)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }

        $user = $this->findUserWithDetails($id);
        if (!$user instanceof User) {
            return $this->json(['error' => SpaApiError::USER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $workerStatus = $user->getWorkerStatus();
        $organization = $user->getOrganization();
        $boss = $user->getBoss();

        $avatarUrl = null;
        if ($user->getAvatarName() !== null && $user->getAvatarName() !== '') {
            $generatedUrl = $this->avatarUrlGenerator->getAvatarUrl($user);
            if ($generatedUrl !== null) {
                $avatarVersion = $user->getUpdatedAt()?->getTimestamp() ?? time();
                $avatarUrl = $generatedUrl . '?v=' . $avatarVersion;
            }
        }

        $roles = [];
        foreach ($user->getRolesRel() as $userRole) {
            $role = $userRole->getRole();
            if (!$role instanceof Role) {
                continue;
            }
            $label = $role->getLabel();
            if ($label === null || $label === '') {
                $label = $role->getRole()?->getLabel() ?? $role->getName();
            }
            $roles[] = [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'label' => $label,
            ];
        }
        if ($roles === []) {
            $roles[] = [
                'id' => null,
                'name' => UserRole::ROLE_USER->value,
                'label' => UserRole::ROLE_USER->getLabel(),
            ];
        }

        return $this->json([
            'user' => [
                'id' => $user->getId(),
                'lastname' => $user->getLastname(),
                'firstname' => $user->getFirstname(),
                'patronymic' => $user->getPatronymic(),
                'login' => $user->getLogin(),
                'phone' => $user->getPhone(),
                'profession' => $user->getProfession(),
                'description' => $user->getDescription(),
                'status' => $workerStatus?->value,
                'statusLabel' => $workerStatus?->getLabel(),
                'organization' => $organization !== null ? [
                    'id' => $organization->getId(),
                    'name' => $organization->getName(),
                    'fullName' => $organization->getFullName(),
                ] : null,
                'boss' => $boss !== null ? [
                    'id' => $boss->getId(),
                    'fullName' => trim(implode(' ', array_filter([
                        $boss->getLastname(),
                        $boss->getFirstname(),
                        $boss->getPatronymic(),
                    ]))),
                ] : null,
                'roles' => $roles,
                'avatarUrl' => $avatarUrl,
                'avatarOriginalUrl' => $avatarUrl !== null ? sprintf('/spa/api/users/%d/avatar', $user->getId()) : null,
                'lastSeenAt' => $user->getLastSeenAt()?->format(\DateTimeInterface::ATOM),
                'createdAt' => $user->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ],
        ]);
    }

    #[Route('/{id}/avatar', name: 'spa_api_user_avatar', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function avatar(int $id, Request $request, #[CurrentUser] ?User $currentUser): Response
    {
        if (!$this->canViewUserProfile($currentUser, $id)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }

        $user = $this->userRepository->find($id);
        if (!$user instanceof User) {
            return $this->json(['error' => SpaApiError::USER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $avatarName = $user->getAvatarName();
        if ($avatarName === null || $avatarName === '' || !$this->avatarStorageService->exists($avatarName)) {
            return $this->json(['error' => SpaApiError::FILE_NOT_FOUND_ON_DISK], Response::HTTP_NOT_FOUND);
        }

        $object = $this->avatarStorageService->getObject($avatarName);
        $stream = $object['Body'];

        $response = new StreamedResponse(static function () use ($stream): void {
            while (!$stream->eof()) {
                echo $stream->read(8192);
                flush();
            }
            $stream->close();
        });
        $filename = basename($avatarName);
        $response->headers->set('Content-Type', (string) ($object['ContentType'] ?? 'image/jpeg'));
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $request->query->getBoolean('inline', true)
                ? HeaderUtils::DISPOSITION_INLINE
                : HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            preg_replace('/[^\x20-\x7e]|%/', '_', $filename) ?: 'avatar',
        ));

        return $response;
    }

    private function findUserWithDetails(int $id): ?User
    {
        return $this->userRepository->createQueryBuilder('u')
            ->leftJoin('u.organization', 'org')->addSelect('org')
            ->leftJoin('u.boss', 'boss')->addSelect('boss')
            ->leftJoin('u.userRoles', 'ur')->addSelect('ur')
            ->leftJoin('ur.role', 'r')->addSelect('r')
            ->where('u.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function canViewUserProfile(?User $currentUser, int $targetUserId): bool
    {
        if (!$currentUser instanceof User) {
            return false;
        }

        return $currentUser->getId() === $targetUserId
            || $this->isGranted('ROLE_ADMIN')
            || $this->isGranted('ROLE_MANAGER');
    }

    private function emptyListResponse(int $page, int $pageSize): JsonResponse
    {
        return $this->json([
            'users' => [],
            'pagination' => [
                'current_page' => $page,
                'total_pages' => 1,
                'total_items' => 0,
                'items_per_page' => $pageSize,
            ],
            'filters' => [
                'statusChoices' => WorkerStatus::getChoices(),
            ],
        ]);
    }

    /**
     * Пагинированный список для SPA: фильтр organization_id — по организации и всем дочерним.
     *
     * @param int[]|null $organizationIds ID организации и потомков (null = без фильтра по организации)
     * @return array{users: User[], total: int, page: int, limit: int, totalPages: int}
     */
    private function findPaginated(
        int $page,
        int $limit,
        string $search,
        ?array $organizationIds,
        ?Role $role,
        ?string $status,
        string $orderBy,
        string $order,
    ): array {
        $offset = ($page - 1) * $limit;

        $orderField = match ($orderBy) {
            'created_at' => 'u.createdAt',
            'last_seen_at' => 'u.lastSeenAt',
            default => 'u.lastname',
        };

        $qb = $this->userRepository->createQueryBuilder('u')
            ->leftJoin('u.organization', 'org')
            ->addSelect('org')
            ->andWhere('u.dismissalDate IS NULL');

        if (\in_array($orderBy, ['created_at', 'last_seen_at'], true)) {
            // null трактуем как самую раннюю дату: ASC — в начале, DESC — в конце
            $nullSort = $order === 'DESC'
                ? sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END', $orderField)
                : sprintf('CASE WHEN %s IS NULL THEN 0 ELSE 1 END', $orderField);

            $qb
                ->orderBy($nullSort, 'ASC')
                ->addOrderBy($orderField, $order);
        } else {
            $qb->orderBy($orderField, $order);
        }

        if ($orderBy === 'lastname') {
            $qb->addOrderBy('u.firstname', $order);
        }

        $countQb = $this->userRepository->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.dismissalDate IS NULL');

        if ($search !== '') {
            $searchCondition = 'LOWER(u.lastname) LIKE LOWER(:search) OR LOWER(u.firstname) LIKE LOWER(:search) OR LOWER(u.patronymic) LIKE LOWER(:search) OR LOWER(u.login) LIKE LOWER(:search) OR LOWER(u.phone) LIKE LOWER(:search) OR LOWER(u.tabNumber) LIKE LOWER(:search)';
            $qb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
            $countQb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
        }

        if ($organizationIds !== null && $organizationIds !== []) {
            $qb->andWhere('u.organization IN (:orgIds)')->setParameter('orgIds', $organizationIds);
            $countQb->andWhere('u.organization IN (:orgIds)')->setParameter('orgIds', $organizationIds);
        }

        if ($role !== null) {
            $roleCondition = $role->getName() === UserRole::ROLE_USER->value
                ? '(EXISTS (SELECT 1 FROM App\Entity\User\UserRole ur WHERE ur.user = u AND ur.role = :role) OR u.userRoles IS EMPTY)'
                : 'EXISTS (SELECT 1 FROM App\Entity\User\UserRole ur WHERE ur.user = u AND ur.role = :role)';
            $qb->andWhere($roleCondition)->setParameter('role', $role);
            $countQb->andWhere($roleCondition)->setParameter('role', $role);
        }

        $statusEnum = $status !== null && $status !== '' ? WorkerStatus::tryFrom($status) : null;
        if ($statusEnum !== null) {
            $qb->andWhere('u.workerStatus = :status')->setParameter('status', $statusEnum);
            $countQb->andWhere('u.workerStatus = :status')->setParameter('status', $statusEnum);
        }

        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        if ($total === 0) {
            return [
                'users' => [],
                'total' => 0,
                'page' => $page,
                'limit' => $limit,
                'totalPages' => 1,
            ];
        }

        $users = $qb
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $totalPages = (int) ceil($total / $limit);

        return [
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages,
        ];
    }
}
