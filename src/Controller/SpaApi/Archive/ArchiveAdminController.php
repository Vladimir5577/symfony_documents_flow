<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\Archive;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\Archive\ArchiveGroup;
use App\Entity\Archive\ArchiveMember;
use App\Entity\User\User;
use App\Enum\Archive\ArchiveRole;
use App\Repository\Archive\ArchiveGroupRepository;
use App\Repository\Archive\ArchiveMemberRepository;
use App\Repository\User\UserRepository;
use App\Service\Archive\ArchivePresenter;
use App\Service\Archive\PaperlessClient;
use App\Service\Archive\PaperlessException;
use App\Service\Archive\PaperlessValidationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Администрирование архива: группы, их состав и общий справочник типов документов.
 *
 * Группу не удаляем: её документы остались бы в Paperless без хозяина в Symfony.
 */
#[Route('/spa/api/archive/admin')]
#[IsGranted('ROLE_ARCHIVE_ADMIN')]
final class ArchiveAdminController extends AbstractController
{
    public function __construct(
        private readonly ArchiveGroupRepository $groupRepo,
        private readonly ArchiveMemberRepository $memberRepo,
        private readonly UserRepository $userRepo,
        private readonly PaperlessClient $paperless,
        private readonly ArchivePresenter $presenter,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/groups', name: 'spa_api_archive_admin_groups_create', methods: ['POST'])]
    public function createGroup(Request $request): JsonResponse
    {
        $name = $this->extractName($request);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        if ($this->groupRepo->findOneBy(['name' => $name]) !== null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NAME_TAKEN], Response::HTTP_CONFLICT);
        }

        try {
            $account = $this->paperless->provisionGroup();
        } catch (PaperlessException) {
            return $this->json(['error' => SpaApiError::ARCHIVE_UNAVAILABLE], Response::HTTP_BAD_GATEWAY);
        }

        $group = (new ArchiveGroup())
            ->setName($name)
            ->setPaperlessGroupId($account['groupId'])
            ->setPaperlessUserId($account['userId'])
            ->setPaperlessToken($account['token']);
        $this->em->persist($group);
        $this->em->flush();

        return $this->json($this->presenter->presentGroup($group), Response::HTTP_CREATED);
    }

    #[Route('/groups/{id}', name: 'spa_api_archive_admin_groups_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function renameGroup(int $id, Request $request): JsonResponse
    {
        $group = $this->groupRepo->find($id);
        if ($group === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $name = $this->extractName($request);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $existing = $this->groupRepo->findOneBy(['name' => $name]);
        if ($existing !== null && $existing->getId() !== $group->getId()) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NAME_TAKEN], Response::HTTP_CONFLICT);
        }

        // В Paperless группа названа служебным именем — переименование только у нас.
        $group->setName($name);
        $this->em->flush();

        return $this->json($this->presenter->presentGroup($group));
    }

    #[Route('/groups/{id}/members', name: 'spa_api_archive_admin_members', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function members(int $id): JsonResponse
    {
        $group = $this->groupRepo->find($id);
        if ($group === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'items' => array_map(
                fn (ArchiveMember $member): array => $this->presenter->presentMember($member),
                $this->memberRepo->findByGroup($group),
            ),
        ]);
    }

    #[Route('/groups/{id}/members', name: 'spa_api_archive_admin_members_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addMember(int $id, Request $request): JsonResponse
    {
        $group = $this->groupRepo->find($id);
        if ($group === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $user = is_int($payload['userId'] ?? null) ? $this->userRepo->find($payload['userId']) : null;
        if (!$user instanceof User) {
            return $this->json(['error' => SpaApiError::USER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        $role = ArchiveRole::tryFrom((string) ($payload['role'] ?? ''));
        if ($role === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_ROLE_INVALID], Response::HTTP_BAD_REQUEST);
        }
        if ($this->memberRepo->findOneByGroupAndUser($group, $user) !== null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_MEMBER_EXISTS], Response::HTTP_CONFLICT);
        }

        $member = (new ArchiveMember())->setGroup($group)->setUser($user)->setRole($role);
        $this->em->persist($member);
        $this->em->flush();

        return $this->json($this->presenter->presentMember($member), Response::HTTP_CREATED);
    }

    #[Route('/members/{id}', name: 'spa_api_archive_admin_members_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function updateMember(int $id, Request $request): JsonResponse
    {
        $member = $this->memberRepo->find($id);
        if ($member === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_MEMBER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode((string) $request->getContent(), true);
        $role = is_array($payload) ? ArchiveRole::tryFrom((string) ($payload['role'] ?? '')) : null;
        if ($role === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_ROLE_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $member->setRole($role);
        $this->em->flush();

        return $this->json($this->presenter->presentMember($member));
    }

    #[Route('/members/{id}', name: 'spa_api_archive_admin_members_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function removeMember(int $id): JsonResponse
    {
        $member = $this->memberRepo->find($id);
        if ($member === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_MEMBER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        $this->em->remove($member);
        $this->em->flush();

        return $this->json(['success' => true]);
    }

    #[Route('/document-types', name: 'spa_api_archive_admin_document_types_create', methods: ['POST'])]
    public function createDocumentType(Request $request): JsonResponse
    {
        $name = $this->extractName($request);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_TYPE_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }

        try {
            $type = $this->paperless->createDocumentType(mb_substr($name, 0, 128));
        } catch (PaperlessValidationException) {
            // Единственное, что Paperless отвергает в одном имени, — повтор.
            return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_TYPE_NAME_TAKEN], Response::HTTP_CONFLICT);
        } catch (PaperlessException) {
            return $this->json(['error' => SpaApiError::ARCHIVE_UNAVAILABLE], Response::HTTP_BAD_GATEWAY);
        }

        return $this->json(['id' => (int) $type['id'], 'name' => (string) $type['name']], Response::HTTP_CREATED);
    }

    /** У документов этого типа тип просто сбросится. */
    #[Route('/document-types/{id}', name: 'spa_api_archive_admin_document_types_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteDocumentType(int $id): JsonResponse
    {
        try {
            if (!$this->paperless->deleteDocumentType($id)) {
                return $this->json(['error' => SpaApiError::ARCHIVE_DOCUMENT_TYPE_NOT_FOUND], Response::HTTP_NOT_FOUND);
            }
        } catch (PaperlessException) {
            return $this->json(['error' => SpaApiError::ARCHIVE_UNAVAILABLE], Response::HTTP_BAD_GATEWAY);
        }

        return $this->json(['success' => true]);
    }

    private function extractName(Request $request): ?string
    {
        $payload = json_decode((string) $request->getContent(), true);
        $name = is_array($payload) && is_string($payload['name'] ?? null) ? trim($payload['name']) : '';

        return $name !== '' ? mb_substr($name, 0, 255) : null;
    }
}
