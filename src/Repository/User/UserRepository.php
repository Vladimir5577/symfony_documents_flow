<?php

namespace App\Repository\User;

use App\Entity\Organization\Organization;
use App\Entity\User\User;
use App\Enum\User\WorkerStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    public const string DISMISSED_FILTER_ACTIVE = 'active';
    public const string DISMISSED_FILTER_DISMISSED = 'dismissed';
    public const string DISMISSED_FILTER_ALL = 'all';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /**
     * @param string $identifier
     * @return User|null
     *
     * Критично: подгрузка ролей и их permissions одним запросом
     *
     * Иначе получите N+1 при is_granted().
     */
    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->createQueryBuilder('u')
            ->leftJoin('u.userRoles', 'ur')->addSelect('ur')
            ->leftJoin('ur.role', 'r')->addSelect('r')
            ->where('u.login = :id')
            ->setParameter('id', $identifier)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Получить пагинированный список пользователей
     *
     * @param int $page Номер страницы (начиная с 1)
     * @param int $limit Количество элементов на странице
     * @param string $search Поиск по ФИО, логину, телефону, табельному номеру
     * @param int|null $organizationId Фильтр по организации (null = все)
     * @param string|null $status Фильтр по статусу (enum value, null = все)
     * @param string $dismissedFilter Фильтр по увольнению: active (по умолчанию), dismissed, all
     * @return array{users: array, total: int, page: int, limit: int, totalPages: int}
     */
    public function findPaginated(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        ?int $organizationId = null,
        ?string $status = null,
        string $dismissedFilter = self::DISMISSED_FILTER_ACTIVE,
    ): array {
        $offset = ($page - 1) * $limit;

        $qb = $this->createQueryBuilder('u')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC');

        $countQb = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)');

        $this->applyDismissedFilter($qb, $dismissedFilter);
        $this->applyDismissedFilter($countQb, $dismissedFilter);

        if ($search !== '') {
            $searchCondition = 'LOWER(u.lastname) LIKE LOWER(:search) OR LOWER(u.firstname) LIKE LOWER(:search) OR LOWER(u.patronymic) LIKE LOWER(:search) OR LOWER(u.login) LIKE LOWER(:search) OR LOWER(u.phone) LIKE LOWER(:search) OR LOWER(u.tabNumber) LIKE LOWER(:search)';
            $qb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
            $countQb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
        }

        if ($organizationId !== null && $organizationId > 0) {
            $qb->andWhere('u.organization = :orgId')->setParameter('orgId', $organizationId);
            $countQb->andWhere('u.organization = :orgId')->setParameter('orgId', $organizationId);
        }

        $statusEnum = $status !== null && $status !== '' ? WorkerStatus::tryFrom($status) : null;
        if ($statusEnum !== null) {
            $qb->andWhere('u.workerStatus = :status')->setParameter('status', $statusEnum);
            $countQb->andWhere('u.workerStatus = :status')->setParameter('status', $statusEnum);
        }

        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $users = $qb
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $totalPages = $total > 0 ? (int) ceil($total / $limit) : 1;

        return [
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * Получить всех активных (не удалённых и не уволенных) пользователей.
     *
     * @return User[]
     */
    public function findAllActive(): array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.dismissalDate IS NULL')
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Пользователи, которые работают с документами в указанной организации.
     *
     * @return User[]
     */
    public function findWorkWithDocumentsByOrganization(Organization $organization): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.organization = :org')
            ->andWhere('u.workWithDocuments = :flag')
            ->andWhere('u.dismissalDate IS NULL')
            ->setParameter('org', $organization)
            ->setParameter('flag', true)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Пользователи, которые работают с документами.
     *
     * @return User[]
     */
    public function findAllWorkWithDocuments(): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.workWithDocuments = :flag')
            ->andWhere('u.dismissalDate IS NULL')
            ->setParameter('flag', true)
            ->orderBy('u.lastname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Найти пользователей по списку id (для отображения выбранных в форме).
     *
     * @param int[] $ids
     * @return User[]
     */
    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ids = array_map('intval', array_filter($ids));
        if ($ids === []) {
            return [];
        }
        return $this->createQueryBuilder('u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Пользователи организации (с подгрузкой ролей для отображения).
     *
     * @return User[]
     */
    public function findByOrganization(Organization $organization): array
    {
        return $this->createQueryBuilder('u')
            ->leftJoin('u.userRoles', 'ur')->addSelect('ur')
            ->leftJoin('ur.role', 'r')->addSelect('r')
            ->where('u.organization = :org')
            ->andWhere('u.dismissalDate IS NULL')
            ->setParameter('org', $organization)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Пользователи с заданной ролью (опционально — только в конкретном узле организации).
     *
     * @return User[]
     */
    public function findByRoleName(string $roleName, ?Organization $organization = null): array
    {
        $qb = $this->createQueryBuilder('u')
            ->join('u.userRoles', 'ur')
            ->join('ur.role', 'r')
            ->where('r.name = :roleName')
            ->andWhere('u.dismissalDate IS NULL')
            ->setParameter('roleName', $roleName);

        if ($organization !== null) {
            $qb->andWhere('u.organization = :org')->setParameter('org', $organization);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Проверяет, есть ли причины, запрещающие физическое удаление пользователя.
     *
     * Одного ON DELETE RESTRICT недостаточно: часть таблиц имеет CASCADE/SET NULL,
     * а микросервисы (Закупки, Канбан) хранят user_id в отдельных БД. Поэтому
     * физически удалять можно только «пустые» учётки без ссылок, без входов и без 1С.
     *
     * @return list<string> Человекочитаемый список причин (пусто = можно удалять)
     */
    public function findDeletionBlockers(User $user): array
    {
        $id = $user->getId();
        if ($id === null) {
            return [];
        }

        $blockers = [];

        if ($user->getOnecPersonId() !== null && $user->getOnecPersonId() !== '') {
            $blockers[] = 'синхронизирован с 1С';
        }
        if ($user->getLastSeenAt() !== null) {
            $blockers[] = 'уже входил на портал';
        }

        $conn = $this->getEntityManager()->getConnection();
        $row = $conn->fetchAssociative(
            <<<'SQL'
                SELECT
                    (
                        EXISTS (SELECT 1 FROM document WHERE created_by_id = :id)
                        OR EXISTS (SELECT 1 FROM document_user_recipient WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM document_comment WHERE author_id = :id)
                        OR EXISTS (SELECT 1 FROM document_comment_file WHERE author_id = :id)
                        OR EXISTS (SELECT 1 FROM document_history WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM document_file_signature WHERE user_id = :id)
                    ) AS has_documents,
                    (
                        EXISTS (SELECT 1 FROM inventory_nomenclature_item WHERE user_id = :id OR created_by_id = :id OR updated_by_id = :id)
                        OR EXISTS (SELECT 1 FROM inventory_nomenclature_history WHERE old_assigned_to_id = :id OR new_assigned_to_id = :id OR changed_by_id = :id)
                        OR EXISTS (SELECT 1 FROM inventory_upd WHERE created_by_id = :id)
                        OR EXISTS (SELECT 1 FROM inventory_upd_file WHERE uploaded_by_id = :id)
                        OR EXISTS (SELECT 1 FROM inventory_access WHERE user_id = :id OR created_by_id = :id)
                    ) AS has_inventory,
                    (
                        EXISTS (SELECT 1 FROM post WHERE author_id = :id)
                        OR EXISTS (SELECT 1 FROM post_user_comment WHERE user_id = :id)
                    ) AS has_posts,
                    (
                        EXISTS (SELECT 1 FROM ack_document WHERE author_id = :id)
                        OR EXISTS (SELECT 1 FROM ack_document_user WHERE user_id = :id)
                    ) AS has_ack,
                    (
                        EXISTS (SELECT 1 FROM analytics_reports WHERE created_by = :id OR approved_by = :id)
                        OR EXISTS (SELECT 1 FROM analytics_report_values WHERE created_by = :id)
                    ) AS has_analytics,
                    (
                        EXISTS (SELECT 1 FROM file_group WHERE owner_id = :id)
                        OR EXISTS (SELECT 1 FROM file_group_file WHERE uploaded_by_id = :id)
                        OR EXISTS (SELECT 1 FROM file_group_member WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM file_group_uploader WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM file_group_file_writer WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM file_user WHERE user_id = :id)
                        OR EXISTS (SELECT 1 FROM user_folder_file WHERE user_id = :id)
                    ) AS has_files,
                    EXISTS (
                        SELECT 1 FROM "user"
                        WHERE id != :id AND (boss_id = :id OR created_by_id = :id OR updated_by_id = :id)
                    ) AS has_users
            SQL,
            ['id' => $id],
        );

        if ($row !== false) {
            if (!empty($row['has_documents'])) {
                $blockers[] = 'документы';
            }
            if (!empty($row['has_inventory'])) {
                $blockers[] = 'имущество или права склада';
            }
            if (!empty($row['has_posts'])) {
                $blockers[] = 'новости или комментарии';
            }
            if (!empty($row['has_ack'])) {
                $blockers[] = 'документы ознакомления';
            }
            if (!empty($row['has_analytics'])) {
                $blockers[] = 'отчёты аналитики';
            }
            if (!empty($row['has_files'])) {
                $blockers[] = 'файлы или группы файлов';
            }
            if (!empty($row['has_users'])) {
                $blockers[] = 'связанные сотрудники';
            }
        }

        return $blockers;
    }

    /**
     * Жёсткое удаление пользователя, если на него нет ни одной бизнес-ссылки.
     *
     * @return array{deleted: bool, notFound?: bool, blockers?: list<string>}
     */
    public function hardDelete(int $id): array
    {
        $user = $this->find($id);
        if (!$user instanceof User) {
            return ['deleted' => false, 'notFound' => true];
        }

        $blockers = $this->findDeletionBlockers($user);
        if ($blockers !== []) {
            return ['deleted' => false, 'blockers' => $blockers];
        }

        $em = $this->getEntityManager();
        $login = $user->getLogin();

        try {
            $em->remove($user);
            $em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return ['deleted' => false, 'blockers' => ['связанные записи в базе данных']];
        }

        if ($login !== null && $login !== '') {
            $em->getConnection()->executeStatement(
                'DELETE FROM refresh_tokens WHERE username = :username',
                ['username' => $login],
            );
        }

        return ['deleted' => true];
    }

    /**
     * Найти активного (не уволенного) пользователя по ID.
     *
     * @param int $id
     * @return User|null
     */
    public function findActive(int $id): ?User
    {
        $user = $this->find($id);
        if (!$user instanceof User || $user->isDismissed()) {
            return null;
        }

        return $user;
    }

    private function applyDismissedFilter(QueryBuilder $qb, string $mode, string $alias = 'u'): void
    {
        if ($mode === self::DISMISSED_FILTER_ACTIVE) {
            $qb->andWhere($alias . '.dismissalDate IS NULL');
        } elseif ($mode === self::DISMISSED_FILTER_DISMISSED) {
            $qb->andWhere($alias . '.dismissalDate IS NOT NULL');
        }
    }

    /**
     * Найти пользователя по логину.
     * Используется для валидации уникальности UniqueEntity.
     * При редактировании исключает текущего пользователя из проверки.
     *
     * @param array<string, mixed> $criteria Критерии (ключ 'login')
     * @param User|null $excludeUser Пользователь, которого исключить (при редактировании)
     * @return User|null
     */
    public function findOneByLogin(array $criteria, ?User $excludeUser = null): ?User
    {
        $login = $criteria['login'] ?? null;
        if ($login === null || $login === '') {
            return null;
        }

        $qb = $this->createQueryBuilder('u')
            ->where('u.login = :login')
            ->setParameter('login', $login)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1);

        if ($excludeUser !== null && $excludeUser->getId() !== null) {
            $qb->andWhere('u.id != :excludeId')
                ->setParameter('excludeId', $excludeUser->getId());
        }

        $result = $qb->getQuery()->getResult();

        return $result[0] ?? null;
    }
}
