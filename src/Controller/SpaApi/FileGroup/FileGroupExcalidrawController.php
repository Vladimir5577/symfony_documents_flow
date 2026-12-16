<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\FileGroup;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\FileGroup\FileGroup;
use App\Entity\FileGroup\FileGroupFile;
use App\Entity\User\User;
use App\Service\FileGroup\ExcalidrawFileCodec;
use App\Service\FileGroup\FileGroupAccess;
use App\Service\FileGroup\FileGroupStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Чтение и запись файлов .excalidraw внутри каталогов общих файлов.
 * Чтение — у всех участников каталога, запись — у владельца, автора и назначенных writers.
 */
#[Route('/spa/api/file-groups/{groupId}/files/{fileId}/excalidraw', requirements: ['groupId' => '\d+', 'fileId' => '\d+'])]
final class FileGroupExcalidrawController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FileGroupAccess $access,
        private readonly FileGroupStorage $storage,
    ) {
    }

    #[Route('', name: 'spa_api_file_group_excalidraw_show', methods: ['GET'])]
    public function show(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $found = $this->findExcalidrawFile($groupId, $fileId, $user);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        [$group, $file, $user] = $found;

        $meta = [
            'id' => (int) $file->getId(),
            'groupId' => (int) $group->getId(),
            'name' => $file->getOriginalName(),
            'folderId' => $file->getFolder() !== null ? (int) $file->getFolder()->getId() : null,
            'canWrite' => $this->access->canWrite($file, $user),
            'canManage' => $this->access->canManage($group, $user),
            'me' => $this->access->presentUser($user),
        ];

        if ($request->query->getBoolean('access')) {
            return $this->json(['file' => $meta]);
        }

        $bytes = $this->storage->readBytes($file);
        if ($bytes === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'file' => [
                ...$meta,
                'scene' => ExcalidrawFileCodec::decode($bytes),
            ],
        ]);
    }

    #[Route('', name: 'spa_api_file_group_excalidraw_save', methods: ['PUT'])]
    public function save(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $found = $this->findExcalidrawFile($groupId, $fileId, $user);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        [, $file, $user] = $found;

        if (!$this->access->canWrite($file, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }

        $raw = $request->getContent();
        if (strlen($raw) > ExcalidrawFileCodec::MAX_BYTES) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TOO_LARGE], Response::HTTP_BAD_REQUEST);
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($payload)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        $encoded = ExcalidrawFileCodec::encode($payload);
        if (!$encoded['ok']) {
            $error = $encoded['reason'] === 'too_large'
                ? SpaApiError::FILE_GROUP_FILE_TOO_LARGE
                : SpaApiError::FILE_GROUP_EXCALIDRAW_INVALID;

            return $this->json(['error' => $error], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->storage->replace($file, $encoded['json']);
        } catch (\Throwable) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }

        $size = strlen($encoded['json']);
        $file->setSize($size);
        $this->em->flush();

        return $this->json(['ok' => true, 'size' => $size]);
    }

    /**
     * @return array{0: FileGroup, 1: FileGroupFile, 2: User}|JsonResponse
     */
    private function findExcalidrawFile(int $groupId, int $fileId, ?User $user): array|JsonResponse
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $group = $this->em->find(FileGroup::class, $groupId);
        $file = $this->em->find(FileGroupFile::class, $fileId);
        if (
            !$group instanceof FileGroup
            || !$file instanceof FileGroupFile
            || $file->getGroup()->getId() !== $group->getId()
            || !$this->access->canRead($group, $user)
        ) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if (!FileGroupStorage::isExcalidraw($file->getStoredName())) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TYPE], Response::HTTP_BAD_REQUEST);
        }

        return [$group, $file, $user];
    }
}
