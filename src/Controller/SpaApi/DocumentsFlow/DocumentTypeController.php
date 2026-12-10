<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\DocumentsFlow;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Document\DocumentType;
use App\Entity\User\User;
use App\Repository\Document\DocumentRepository;
use App\Repository\Document\DocumentTypeRepository;
use App\Service\SpaApi\Documents\DocumentApiPresenter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/documents-flow')]
final class DocumentTypeController extends AbstractController
{
    public function __construct(
        private readonly DocumentTypeRepository $documentTypeRepository,
        private readonly DocumentRepository $documentRepository,
        private readonly DocumentApiPresenter $presenter,
    ) {
    }

    #[Route('/types', name: 'spa_api_documents_flow_types', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $types = $this->documentTypeRepository->findBy([], ['name' => 'ASC']);

        return $this->json([
            'types' => array_map(
                fn ($type) => $this->presenter->presentType($type),
                $types,
            ),
        ]);
    }

    /** Название документа по умолчанию: «{Тип} {id предыдущего документа этого типа + 1}». */
    #[Route('/types/{id}/default-name', name: 'spa_api_documents_flow_type_default_name', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function defaultName(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $type = $this->documentTypeRepository->find($id);
        if (!$type instanceof DocumentType) {
            return $this->json(['error' => SpaApiError::DOCUMENT_TYPE_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $lastId = (int) ($this->documentRepository->createQueryBuilder('d')
            ->select('MAX(d.id)')
            ->where('d.documentType = :type')
            ->setParameter('type', $type)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);
        $nextNumber = $lastId + 1;
        $typeName = trim((string) $type->getName());
        $name = $typeName !== '' ? sprintf('%s %d', $typeName, $nextNumber) : (string) $nextNumber;

        return $this->json([
            'name' => $name,
            'nextNumber' => $nextNumber,
        ]);
    }
}
