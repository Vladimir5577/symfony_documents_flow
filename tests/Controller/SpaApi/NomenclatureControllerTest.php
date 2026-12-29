<?php

declare(strict_types=1);

namespace App\Tests\Controller\SpaApi;

use App\Controller\SpaApi\Inventory\NomenclatureController;
use App\Entity\Inventory\Nomenclature;
use App\Repository\Inventory\ItemCategoryRepository;
use App\Repository\Inventory\NomenclatureItemRepository;
use App\Repository\Inventory\NomenclatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class NomenclatureControllerTest extends TestCase
{
    public static function lists(): iterable
    {
        yield 'page' => [['page' => 2, 'page_size' => 2], true, [9, 4]];
        yield 'picker' => [['limit' => 2, 'search' => 'a'], true, [9, 4]];
        yield 'full' => [[], true, null];
        yield 'manager' => [['limit' => 2], false, null];
        yield 'empty page' => [['page' => 3, 'page_size' => 2], true, [], true];
    }

    #[DataProvider('lists')]
    public function testList(array $query, bool $admin, ?array $ids, bool $empty = false): void
    {
        $items = [];
        foreach ($empty ? [] : [9, 4] as $id) {
            $item = $this->createStub(Nomenclature::class);
            $item->method('getId')->willReturn($id);
            $items[] = $item;
        }
        $repository = $this->createStub(NomenclatureRepository::class);
        $repository->method('findAllOrdered')->willReturn($items);
        $repository->method('findPaginated')->willReturn([
            'items' => $items, 'page' => $query['page'] ?? 1, 'limit' => 2, 'totalPages' => 2, 'total' => 4,
        ]);
        $counts = $this->createMock(NomenclatureItemRepository::class);
        if ($admin && !$empty) {
            $counts->expects(self::once())->method('countGroupedByNomenclature')
                ->with($ids)->willReturn([4 => ['total' => 3, 'assigned' => 1]]);
        } else {
            $counts->expects(self::never())->method('countGroupedByNomenclature');
        }
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => $role === 'ROLE_INVENTORY_ADMIN' && $admin,
        );
        $container = new Container();
        $container->set('security.authorization_checker', $checker);
        $controller = new NomenclatureController(
            $repository,
            $this->createStub(ItemCategoryRepository::class),
            $counts,
            $this->createStub(EntityManagerInterface::class),
        );
        $controller->setContainer($container);

        $data = json_decode($controller->list(new Request($query))->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($empty ? [] : [9, 4], array_column($data['nomenclature'], 'id'));
        self::assertSame($admin && !$empty ? [0, 3] : [], array_column($data['nomenclature'], 'total'));
        self::assertSame($admin && !$empty ? [0, 1] : [], array_column($data['nomenclature'], 'assigned'));
        self::assertSame($query['page'] ?? null, $data['pagination']['current_page'] ?? null);
    }
}
