<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\FileGroup;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\FileGroup\FileGroup;
use App\Entity\FileGroup\FileGroupFile;
use App\Entity\User\User;
use App\Service\FileGroup\FileGroupStorage;
use App\Service\FileGroup\OfficeFileName;
use App\Service\OnlyOffice\BlankOffice;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Личный стол. Файлы лежат в скрытом каталоге file_group.personal.
 * Запись в MinIO — тем же ключом, что у общих файлов; правки OnlyOffice пишет кнопка «Сохранить».
 */
#[Route('/spa/api/office')]
final class OfficeController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FileGroupStorage $storage,
    ) {
    }

    #[Route('', name: 'spa_api_office_show', methods: ['GET'])]
    public function show(#[CurrentUser] ?User $user): JsonResponse
    {
        $group = $this->desk($this->user($user));

        return $this->json([
            'groupId' => (int) $group->getId(),
            'files' => $this->files($group),
        ]);
    }

    #[Route('/files', name: 'spa_api_office_file_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $format = (string) ($body['format'] ?? '');
        if (!isset(FileGroupStorage::OFFICE[$format]) || $format === 'pdf') {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TYPE], Response::HTTP_BAD_REQUEST);
        }
        $group = $this->desk($user);
        $name = OfficeFileName::allocate(is_string($body['name'] ?? null) ? $body['name'] : '', $format, $this->taken($group));
        if ($name === null) {
            return $this->json(['error' => SpaApiError::DOCUMENT_FILE_NAME_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $path = BlankOffice::create($format);
        if ($path === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }
        try {
            $uploaded = new UploadedFile($path, $name, FileGroupStorage::OFFICE[$format][0], null, true);
            $file = $this->storage->store($group, $uploaded, $name, null);
        } catch (\RuntimeException) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->em->persist($file);
        $this->em->flush();

        return $this->json([
            'groupId' => (int) $group->getId(),
            'file' => $this->present($file),
        ], Response::HTTP_CREATED);
    }

    private function user(?User $user): User
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * ponytail: два одновременных первых захода упрутся в uniq_file_group_personal_owner.
     * Повтор GET создаёт стол заново не будет — строка уже есть, запрос просто повторяют.
     */
    private function desk(User $user): FileGroup
    {
        $group = $this->em->getRepository(FileGroup::class)->findOneBy([
            'owner' => $user,
            'personal' => true,
        ]);
        if ($group instanceof FileGroup) {
            return $group;
        }
        $group = new FileGroup($user, 'Офис');
        $group->markPersonal();
        $this->em->persist($group);
        $this->em->flush();

        return $group;
    }

    /** @return array<string, true> */
    private function taken(FileGroup $group): array
    {
        $taken = [];
        foreach ($group->getFiles() as $file) {
            if ($file->getFolder() !== null) {
                continue;
            }
            $taken[mb_strtolower($file->getOriginalName())] = true;
        }

        return $taken;
    }

    /** @return list<array{id: int, name: string, size: int, createdAt: string}> */
    private function files(FileGroup $group): array
    {
        $rows = [];
        foreach ($group->getFiles() as $file) {
            if ($file->getFolder() !== null) {
                continue;
            }
            $rows[] = $this->present($file);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));

        return $rows;
    }

    /** @return array{id: int, name: string, size: int, createdAt: string} */
    private function present(FileGroupFile $file): array
    {
        return [
            'id' => (int) $file->getId(),
            'name' => $file->getOriginalName(),
            'size' => $file->getSize(),
            'createdAt' => $file->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
