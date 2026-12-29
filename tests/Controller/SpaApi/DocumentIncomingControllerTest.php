<?php

declare(strict_types=1);

namespace App\Tests\Controller\SpaApi;

use App\Controller\SpaApi\DocumentsFlow\DocumentIncomingController;
use App\Entity\User\User;
use App\Repository\Document\DocumentUserRecipientRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class DocumentIncomingControllerTest extends KernelTestCase
{
    public function testCountReturnsOnlyCurrentRecipientsTotal(): void
    {
        $user = new User();
        $repository = $this->createMock(DocumentUserRecipientRepository::class);
        $repository->expects(self::once())->method('countNewIncomingForUser')
            ->with(self::identicalTo($user))->willReturn(7);
        $repository->expects(self::never())->method('findPaginatedByUser');
        $container = self::getContainer();
        $container->set(DocumentUserRecipientRepository::class, $repository);

        $response = $container->get(DocumentIncomingController::class)->count($user);

        self::assertSame(['total' => 7], json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testAnonymousCountIsDenied(): void
    {
        $controller = self::getContainer()->get(DocumentIncomingController::class);

        $this->expectException(AccessDeniedException::class);
        $controller->count(null);
    }
}
