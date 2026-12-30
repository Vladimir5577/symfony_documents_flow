<?php

namespace App\Repository\Organization;

use App\Entity\Organization\Organization;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Organization>
 */
class OrganizationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Organization::class);
    }

    /**
     * Найти организацию по полному названию.
     * Используется для валидации уникальности.
     *
     * @param array<string, mixed> $criteria Массив критериев (ключ 'fullName' содержит полное название)
     * @param Organization|null $excludeOrganization Организация, которую нужно исключить из проверки (для редактирования)
     */
    public function findOneByFullName(array $criteria, ?Organization $excludeOrganization = null): ?Organization
    {
        $fullName = $criteria['fullName'] ?? null;
        if ($fullName === null) {
            return null;
        }

        $qb = $this->createQueryBuilder('o')
            ->where('o.fullName = :fullName')
            ->setParameter('fullName', $fullName)
            ->orderBy('o.id', 'ASC')
            ->setMaxResults(1);

        if ($excludeOrganization !== null && $excludeOrganization->getId() !== null) {
            $qb->andWhere('o.id != :excludeId')
                ->setParameter('excludeId', $excludeOrganization->getId());
        }

        $result = $qb->getQuery()->getResult();
        return $result[0] ?? null;
    }

    /**
     * Получить все родительские организации (где parent IS NULL)
     *
     * @return Organization[]
     */
    public function findAllParentOrganizations(): array
    {
        return $this->createQueryBuilder('o')
            ->where('o.parent IS NULL')
            ->orderBy('o.fullName', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Получить дерево организаций с дочерними (рекурсивно)
     * Для админа — все родительские организации с полным деревом дочерних.
     * Для обычного пользователя — организация пользователя и её дочерние
     * (если пользователь в дочерней организации — эта организация и её дети).
     *
     * @param Organization|null $userOrganization Организация пользователя (null для админа)
     * @return Organization[]
     */
    public function getOrganizationTree(?Organization $userOrganization = null): array
    {
        if ($userOrganization === null) {
            // Для админа — все родительские организации с полным деревом
            return $this->findAllParentOrganizations();
        }

        // Для обычного пользователя — его организация и дочерние к ней
        return [$userOrganization];
    }

    /**
     * Загрузить организацию со всеми дочерними организациями (рекурсивно, до 5 уровней)
     *
     * @param int $organizationId ID организации
     * @return Organization|null
     */
    public function findWithChildren(int $organizationId): ?Organization
    {
        return $this->createQueryBuilder('o')
            ->leftJoin('o.childOrganizations', 'co1')->addSelect('co1')
            ->leftJoin('co1.childOrganizations', 'co2')->addSelect('co2')
            ->leftJoin('co2.childOrganizations', 'co3')->addSelect('co3')
            ->leftJoin('co3.childOrganizations', 'co4')->addSelect('co4')
            ->leftJoin('co4.childOrganizations', 'co5')->addSelect('co5')
            ->where('o.id = :id')
            ->setParameter('id', $organizationId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Получить пагинированный список организаций.
     * Без поиска — только корневые (parent IS NULL). С поиском — по всем организациям (включая дочерние).
     *
     * @param int $page Номер страницы (начиная с 1)
     * @param int $limit Количество элементов на странице
     * @param string $search Поиск по названию, адресу, телефону, email (при непустом поиске ищем по всем уровням)
     * @return array{organizations: array, total: int, page: int, limit: int, totalPages: int}
     */
    public function findPaginated(int $page = 1, int $limit = 10, string $search = ''): array
    {
        $offset = ($page - 1) * $limit;

        $qb = $this->createQueryBuilder('o')
            ->orderBy('o.id', 'ASC');

        $countQb = $this->createQueryBuilder('o')
            ->select('COUNT(o.id)');

        if ($search !== '') {
            $searchCondition = 'LOWER(o.name) LIKE LOWER(:search) OR LOWER(o.fullName) LIKE LOWER(:search) OR LOWER(o.legalAddress) LIKE LOWER(:search) OR LOWER(o.actualAddress) LIKE LOWER(:search) OR LOWER(o.phone) LIKE LOWER(:search) OR LOWER(o.email) LIKE LOWER(:search)';
            $qb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
            $countQb->andWhere($searchCondition)->setParameter('search', '%' . $search . '%');
        } else {
            $qb->andWhere('o.parent IS NULL');
            $countQb->andWhere('o.parent IS NULL');
        }

        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $organizations = $qb
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $totalPages = $total > 0 ? (int) ceil($total / $limit) : 1;

        return [
            'organizations' => $organizations,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * Проверяет, есть ли привязки, запрещающие физическое удаление организации.
     *
     * @return list<string> Человекочитаемый список причин (пусто = можно удалять)
     */
    public function findDeletionBlockers(int $id): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $row = $conn->fetchAssociative(
            <<<'SQL'
                SELECT
                    EXISTS (SELECT 1 FROM "user" WHERE organization_id = :id) AS has_users,
                    EXISTS (SELECT 1 FROM organization WHERE parent_id = :id) AS has_children,
                    EXISTS (SELECT 1 FROM document WHERE organization_creator_id = :id) AS has_documents,
                    (
                        EXISTS (SELECT 1 FROM inventory_nomenclature_item WHERE organization_id = :id)
                        OR EXISTS (SELECT 1 FROM inventory_upd WHERE organization_id = :id)
                    ) AS has_inventory,
                    EXISTS (SELECT 1 FROM inventory_access WHERE organization_id = :id) AS has_inventory_access
            SQL,
            ['id' => $id],
        );

        if ($row === false) {
            return [];
        }

        $blockers = [];
        if (!empty($row['has_users'])) {
            $blockers[] = 'сотрудники';
        }
        if (!empty($row['has_children'])) {
            $blockers[] = 'дочерние подразделения';
        }
        if (!empty($row['has_documents'])) {
            $blockers[] = 'документы';
        }
        if (!empty($row['has_inventory'])) {
            $blockers[] = 'имущество или УПД';
        }
        if (!empty($row['has_inventory_access'])) {
            $blockers[] = 'права доступа к складу';
        }

        return $blockers;
    }

    /**
     * Жёсткое удаление организации, если на неё нет ни одной ссылки.
     *
     * @return array{deleted: bool, notFound?: bool, blockers?: list<string>}
     */
    public function deleteById(int $id): array
    {
        $organization = $this->find($id);
        if (!$organization instanceof Organization) {
            return ['deleted' => false, 'notFound' => true];
        }

        $blockers = $this->findDeletionBlockers($id);
        if ($blockers !== []) {
            return ['deleted' => false, 'blockers' => $blockers];
        }

        $em = $this->getEntityManager();
        try {
            $em->remove($organization);
            $em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return ['deleted' => false, 'blockers' => ['связанные записи в базе данных']];
        }

        return ['deleted' => true];
    }

    /**
     * Получить ID организации и всех её дочерних (рекурсивно).
     *
     * @return int[]
     */
    public function findOrganizationWithChildrenIds(int $orgId): array
    {
        $org = $this->findWithChildren($orgId);
        if ($org === null) {
            return [];
        }

        $ids = [];
        $this->collectIds($org, $ids);

        return $ids;
    }

    private function collectIds(Organization $org, array &$ids): void
    {
        $ids[] = $org->getId();
        foreach ($org->getChildOrganizations() as $child) {
            $this->collectIds($child, $ids);
        }
    }
}
