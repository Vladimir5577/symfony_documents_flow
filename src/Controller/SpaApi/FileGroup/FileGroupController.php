<?php

declare(strict_types=1);

namespace App\Controller\SpaApi\FileGroup;

use App\Controller\SpaApi\SpaApiError;
use App\Entity\FileGroup\FileGroup;
use App\Entity\FileGroup\FileGroupFile;
use App\Entity\FileGroup\FileGroupFolder;
use App\Entity\User\User;
use App\Repository\User\UserRepository;
use App\Service\File\UniqueFileName;
use App\Service\FileGroup\BlankFileFactory;
use App\Service\FileGroup\ExcalidrawFileCodec;
use App\Service\FileGroup\FileGroupAccess;
use App\Service\FileGroup\FileGroupEditorSession;
use App\Service\FileGroup\FileGroupExcalidrawSession;
use App\Service\FileGroup\FileGroupImageUrlGenerator;
use App\Service\FileGroup\FileGroupRealtime;
use App\Service\FileGroup\FileGroupStorage;
use App\Service\OnlyOffice\DocxBlank;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/spa/api/file-groups')]
final class FileGroupController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly FileGroupAccess $access,
        private readonly FileGroupStorage $storage,
        private readonly FileGroupImageUrlGenerator $imageUrls,
        private readonly FileGroupEditorSession $sessions,
        private readonly FileGroupExcalidrawSession $excalidrawSessions,
        private readonly FileGroupRealtime $realtime,
    ) {
    }

    #[Route('', name: 'spa_api_file_groups_list', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $personal = $this->ensurePersonalGroup($user);
        // MEMBER OF — без join members: иначе Doctrine гидрирует коллекцию
        // только текущим пользователем и memberCount становится 1.
        /** @var list<FileGroup> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('g', 'o')
            ->from(FileGroup::class, 'g')
            ->join('g.owner', 'o')
            ->where('g.personal = false')
            ->andWhere('g.owner = :user OR :user MEMBER OF g.members')
            ->setParameter('user', $user)
            ->orderBy('g.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
        $allGroups = [$personal, ...$rows];
        $folderCounts = $this->folderCountsByGroup($allGroups);
        $groups = [];
        foreach ($allGroups as $group) {
            $groups[] = $this->summary($group, $user, $folderCounts[(int) $group->getId()] ?? 0);
        }

        return $this->json(['groups' => $groups]);
    }

    #[Route('', name: 'spa_api_file_groups_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $name = $this->cleanName($body['name'] ?? null);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $group = new FileGroup($user, $name);
        $this->em->persist($group);
        $this->em->flush();

        return $this->json(['group' => $this->summary($group, $user)], Response::HTTP_CREATED);
    }

    #[Route('/{groupId}', name: 'spa_api_file_groups_show', requirements: ['groupId' => '\d+'], methods: ['GET'])]
    public function show(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }

        return $this->respond($group, $user, $request->query->getInt('folderId'));
    }

    #[Route('/{groupId}', name: 'spa_api_file_groups_rename', requirements: ['groupId' => '\d+'], methods: ['PATCH'])]
    public function rename(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $name = $this->cleanName($body['name'] ?? null);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $group->setName($name);
        $this->em->flush();
        $this->realtime->catalogChanged($group, $user, 'group_renamed');

        return $this->json(['group' => $this->summary($group, $user)]);
    }

    #[Route('/{groupId}', name: 'spa_api_file_groups_delete', requirements: ['groupId' => '\d+'], methods: ['DELETE'])]
    public function delete(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        $files = $group->getFiles()->toArray();
        $auth = $this->authorizationHeader($request);
        foreach ($files as $file) {
            if (FileGroupStorage::isExcalidraw($file->getStoredName())) {
                $this->excalidrawSessions->dropRoom($groupId, (int) $file->getId(), $auth);
            }
        }
        $this->em->remove($group);
        $this->em->flush();
        $this->storage->deleteFiles($files);
        $this->realtime->groupDeleted($groupId, $user);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{groupId}/members', name: 'spa_api_file_groups_member_add', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function addMember(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $member = $this->em->find(User::class, (int) ($body['userId'] ?? 0));
        if (!$member instanceof User) {
            return $this->json(['error' => SpaApiError::USER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        if ($this->access->isOwner($group, $member)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_OWNER_NOT_MEMBER], Response::HTTP_BAD_REQUEST);
        }
        $already = $group->getMembers()->contains($member);
        $group->addMember($member);
        foreach ($group->getFiles() as $file) {
            if ($file->getUploadedBy()?->getId() === $member->getId()) {
                $file->addWriter($member);
            }
        }
        $this->em->flush();
        if (!$already) {
            $this->realtime->notifyMemberAdded($group, $user, $member);
        }

        return $this->respondChanged($group, $user, (int) ($body['folderId'] ?? 0), 'member_added');
    }

    #[Route('/{groupId}/members/{userId}', name: 'spa_api_file_groups_member_remove', requirements: ['groupId' => '\d+', 'userId' => '\d+'], methods: ['DELETE'])]
    public function removeMember(int $groupId, int $userId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $selfLeave = $user->getId() === $userId;
        // Владелец снимает участника; участник может только сам себя убрать («покинуть»).
        $group = $selfLeave ? $this->readable($groupId, $user) : $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        if ($selfLeave && $this->access->isOwner($group, $user)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_OWNER_NOT_MEMBER], Response::HTTP_BAD_REQUEST);
        }
        $member = $this->member($group, $userId);
        if (!$member instanceof User) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_MEMBER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        // ponytail: drop по каждому файлу группы. Один вызов на файл, пока файлов в группе немного.
        $excalidrawFileIds = [];
        foreach ($group->getFiles() as $file) {
            $file->removeWriter($member);
            if (FileGroupStorage::isExcalidraw($file->getStoredName())) {
                $excalidrawFileIds[] = (int) $file->getId();
            } else {
                $this->sessions->dropUser((int) $file->getId(), $userId);
            }
        }
        $group->removeMember($member);
        $this->em->flush();
        if (!$selfLeave) {
            $auth = $this->authorizationHeader($request);
            foreach ($excalidrawFileIds as $excalidrawFileId) {
                $this->excalidrawSessions->dropUsers($groupId, $excalidrawFileId, [$userId], $auth);
            }
        }

        if ($selfLeave) {
            $this->realtime->catalogChanged($group, $user, 'member_left');

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $this->realtime->notifyMemberRemoved($group, $user, $member);

        return $this->respondChanged($group, $user, $request->query->getInt('folderId'), 'member_removed');
    }

    #[Route('/{groupId}/members/{userId}', name: 'spa_api_file_groups_member_upload', requirements: ['groupId' => '\d+', 'userId' => '\d+'], methods: ['PATCH'])]
    public function memberUpload(int $groupId, int $userId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        $member = $this->member($group, $userId);
        if (!$member instanceof User) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_MEMBER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        if (!is_bool($body['canUpload'] ?? null)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $wasUploader = $group->getUploaders()->contains($member);
        if ($body['canUpload']) {
            $group->addUploader($member);
        } else {
            $group->removeUploader($member);
        }
        $this->em->flush();

        if ($wasUploader && !$body['canUpload']) {
            $this->realtime->notifyUploadRevoked($group, $user, $member);
        } elseif (!$wasUploader && $body['canUpload']) {
            $this->realtime->notifyUploadGranted($group, $user, $member);
        }

        return $this->respondChanged($group, $user, (int) ($body['folderId'] ?? 0), 'member_upload');
    }

    #[Route('/{groupId}/folders', name: 'spa_api_file_groups_folders_list', requirements: ['groupId' => '\d+'], methods: ['GET'])]
    public function listFolders(int $groupId, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        /** @var list<array{id: int|string, name: string, parentId: int|string|null}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('f.id AS id', 'f.name AS name', 'IDENTITY(f.parent) AS parentId')
            ->from(FileGroupFolder::class, 'f')
            ->where('f.group = :group')
            ->setParameter('group', $group)
            ->getQuery()
            ->getArrayResult();
        $folders = [];
        foreach ($rows as $row) {
            $folders[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'parentId' => $row['parentId'] !== null ? (int) $row['parentId'] : null,
            ];
        }
        usort($folders, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));

        return $this->json(['folders' => $folders]);
    }

    #[Route('/{groupId}/folders', name: 'spa_api_file_groups_folder_create', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function createFolder(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $name = $this->cleanName($body['name'] ?? null);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $parentId = (int) ($body['parentId'] ?? 0);
        $parent = null;
        if ($parentId > 0) {
            $found = $this->folderIn($group, $parentId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            $parent = $found;
        }
        if ($this->folderNameTaken($group, $parent, $name)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_EXISTS], Response::HTTP_CONFLICT);
        }
        $this->em->persist(new FileGroupFolder($group, $name, $parent));
        $this->em->flush();

        return $this->respondChanged($group, $user, $parentId, 'folder_created', Response::HTTP_CREATED);
    }

    #[Route('/{groupId}/folders/{folderId}/parent', name: 'spa_api_file_groups_folder_move', requirements: ['groupId' => '\d+', 'folderId' => '\d+'], methods: ['PATCH'])]
    public function moveFolder(int $groupId, int $folderId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $folder = $this->folderIn($group, $folderId);
        if ($folder instanceof JsonResponse) {
            return $folder;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $parentId = (int) ($body['parentId'] ?? 0);
        $parent = null;
        if ($parentId > 0) {
            if ($parentId === $folderId) {
                return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_LOOP], Response::HTTP_BAD_REQUEST);
            }
            $found = $this->folderIn($group, $parentId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            if (isset($this->folderIdsUnder($group, $folderId)[$parentId])) {
                return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_LOOP], Response::HTTP_BAD_REQUEST);
            }
            $parent = $found;
        }
        $resolvedName = UniqueFileName::resolveFolderName(
            $folder->getName(),
            $this->siblingFolderNames($group, $parent, $folderId),
        );
        $folder->setParent($parent);
        $folder->setName($resolvedName);
        $this->em->flush();

        return $this->respondChanged(
            $group,
            $user,
            $parentId,
            'folder_moved',
            extra: ['movedFolderName' => $resolvedName],
        );
    }

    #[Route('/{groupId}/folders/{folderId}', name: 'spa_api_file_groups_folder_rename', requirements: ['groupId' => '\d+', 'folderId' => '\d+'], methods: ['PATCH'])]
    public function renameFolder(int $groupId, int $folderId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $folder = $this->folderIn($group, $folderId);
        if ($folder instanceof JsonResponse) {
            return $folder;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $name = $this->cleanName($body['name'] ?? null);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        if ($this->folderNameTaken($group, $folder->getParent(), $name, $folderId)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_EXISTS], Response::HTTP_CONFLICT);
        }
        $folder->setName($name);
        $this->em->flush();

        return $this->respondChanged($group, $user, (int) ($folder->getParent()?->getId() ?? 0), 'folder_renamed');
    }

    #[Route('/{groupId}/folders/{folderId}', name: 'spa_api_file_groups_folder_delete', requirements: ['groupId' => '\d+', 'folderId' => '\d+'], methods: ['DELETE'])]
    public function deleteFolder(int $groupId, int $folderId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $folder = $this->folderIn($group, $folderId);
        if ($folder instanceof JsonResponse) {
            return $folder;
        }
        $parentId = (int) ($folder->getParent()?->getId() ?? 0);
        $this->deleteFolderTree($group, $folder, $this->authorizationHeader($request));

        return $this->respondChanged($group, $user, $parentId, 'folder_deleted');
    }

    #[Route('/{groupId}/files/create', name: 'spa_api_file_groups_file_create', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function createFile(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        if (!$this->access->canUpload($group, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $format = strtolower(trim((string) ($body['format'] ?? '')));
        if (!in_array($format, FileGroupStorage::CREATABLE_FORMATS, true)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TYPE], Response::HTTP_BAD_REQUEST);
        }
        $template = is_string($body['template'] ?? null) ? trim($body['template']) : null;
        if ($template === '') {
            $template = null;
        }
        if ($template !== null && ($format !== 'docx' || DocxBlank::documentType($template) === null)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TYPE], Response::HTTP_BAD_REQUEST);
        }
        $rawName = $body['name'] ?? null;
        if ($template !== null && (!is_string($rawName) || trim($rawName) === '')) {
            $rawName = DocxBlank::documentType($template);
        }
        $name = $this->createdFileName($rawName, $format);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $folderId = (int) ($body['folderId'] ?? 0);
        $folder = null;
        if ($folderId > 0) {
            $found = $this->folderIn($group, $folderId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            $folder = $found;
        }
        if ($template !== null) {
            $autofill = array_key_exists('autofill', $body) ? (bool) $body['autofill'] : true;
            $bytes = $this->templateBytes($template, $autofill ? $user : null);
        } else {
            $bytes = BlankFileFactory::createBytes($format);
        }
        if ($bytes === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }
        $name = UniqueFileName::resolveFileName($name, $this->siblingFileNames($group, $folder));
        try {
            $file = $this->storage->storeBytes($group, $bytes, $name, $folder);
        } catch (\RuntimeException) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }
        if (!$this->access->isOwner($group, $user)) {
            $file->setUploadedBy($user);
            $file->addWriter($user);
        }
        $this->em->persist($file);
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->storage->deleteFile($file);
            throw $e;
        }
        if (!$group->isPersonal()) {
            $this->realtime->notifyFileUploaded($group, $user, $file);
        }
        $this->realtime->catalogChanged($group, $user, 'file_uploaded');

        $payload = $this->detail($group, $user, $folderId);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        $payload['createdFileId'] = (int) $file->getId();
        $payload['createdFileName'] = $file->getOriginalName();

        return $this->json($payload, Response::HTTP_CREATED);
    }

    #[Route('/{groupId}/files', name: 'spa_api_file_groups_file_upload', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function upload(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        if (!$this->access->canUpload($group, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }
        $upload = $request->files->get('file');
        if ($upload instanceof UploadedFile && in_array($upload->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TOO_LARGE], Response::HTTP_BAD_REQUEST);
        }
        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
            return $this->json(['error' => SpaApiError::FILE_NOT_PROVIDED], Response::HTTP_BAD_REQUEST);
        }
        $name = $this->originalName($upload);
        if ($name === null) {
            return $this->json(['error' => SpaApiError::FILE_NOT_PROVIDED], Response::HTTP_BAD_REQUEST);
        }
        $maxBytes = FileGroupStorage::isExcalidraw($name)
            ? ExcalidrawFileCodec::MAX_BYTES
            : FileGroupStorage::MAX_BYTES;
        $size = $upload->getSize();
        if ($size === false || $size > $maxBytes) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_TOO_LARGE], Response::HTTP_BAD_REQUEST);
        }
        if (FileGroupStorage::isExcalidraw($name)) {
            $raw = @file_get_contents($upload->getPathname());
            if ($raw === false || !ExcalidrawFileCodec::validateUpload($raw)) {
                return $this->json(['error' => SpaApiError::FILE_GROUP_EXCALIDRAW_INVALID], Response::HTTP_BAD_REQUEST);
            }
        }
        $rawFolder = $request->request->get('folderId');
        $folder = null;
        $folderId = 0;
        if ($rawFolder !== null && $rawFolder !== '') {
            $folderId = (int) $rawFolder;
            $found = $this->folderIn($group, $folderId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            $folder = $found;
        }
        $name = UniqueFileName::resolveFileName($name, $this->siblingFileNames($group, $folder));
        try {
            $file = $this->storage->store($group, $upload, $name, $folder);
        } catch (\RuntimeException) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }
        if (!$this->access->isOwner($group, $user)) {
            $file->setUploadedBy($user);
            $file->addWriter($user);
        }
        $this->em->persist($file);
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->storage->deleteFile($file);
            throw $e;
        }
        if (!$group->isPersonal()) {
            $this->realtime->notifyFileUploaded($group, $user, $file);
        }

        return $this->respondChanged(
            $group,
            $user,
            $folderId,
            'file_uploaded',
            Response::HTTP_CREATED,
            ['uploadedFileName' => $file->getOriginalName()],
        );
    }

    #[Route('/{groupId}/files/{fileId}', name: 'spa_api_file_groups_file_delete', requirements: ['groupId' => '\d+', 'fileId' => '\d+'], methods: ['DELETE'])]
    public function deleteFile(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $file = $this->fileIn($group, $fileId);
        if ($file instanceof JsonResponse) {
            return $file;
        }
        $folderId = (int) ($file->getFolder()?->getId() ?? 0);
        if (FileGroupStorage::isExcalidraw($file->getStoredName())) {
            $this->excalidrawSessions->dropRoom($groupId, $fileId, $this->authorizationHeader($request));
        }
        $this->em->remove($file);
        $this->em->flush();
        $this->storage->deleteFile($file);

        return $this->respondChanged(
            $group,
            $user,
            $request->query->getInt('folderId') ?: $folderId,
            'file_deleted',
        );
    }

    #[Route('/{groupId}/files/{fileId}/folder', name: 'spa_api_file_groups_file_move', requirements: ['groupId' => '\d+', 'fileId' => '\d+'], methods: ['PATCH'])]
    public function moveFile(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $file = $this->fileIn($group, $fileId);
        if ($file instanceof JsonResponse) {
            return $file;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $folderId = (int) ($body['folderId'] ?? 0);
        $folder = null;
        if ($folderId > 0) {
            $found = $this->folderIn($group, $folderId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            $folder = $found;
        }
        $resolvedName = UniqueFileName::resolveFileName(
            $file->getOriginalName(),
            $this->siblingFileNames($group, $folder, $fileId),
        );
        $file->setFolder($folder);
        $file->setOriginalName($resolvedName);
        $this->em->flush();

        return $this->respondChanged(
            $group,
            $user,
            $folderId,
            'file_moved',
            extra: ['movedFileName' => $resolvedName],
        );
    }

    #[Route('/{groupId}/files/{fileId}', name: 'spa_api_file_groups_file_rename', requirements: ['groupId' => '\d+', 'fileId' => '\d+'], methods: ['PATCH'])]
    public function renameFile(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $file = $this->fileIn($group, $fileId);
        if ($file instanceof JsonResponse) {
            return $file;
        }
        if (!$this->access->canRenameFile($file, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $rawName = $body['name'] ?? null;
        if (!is_string($rawName) || trim($rawName) === '') {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NAME_REQUIRED], Response::HTTP_BAD_REQUEST);
        }
        $candidate = UniqueFileName::renameWithStoredExtension($rawName, $file->getStoredName());
        if ($candidate === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_NAME_INVALID], Response::HTTP_BAD_REQUEST);
        }

        $folder = $file->getFolder();
        $resolvedName = UniqueFileName::resolveFileName(
            $candidate,
            $this->siblingFileNames($group, $folder, $fileId),
        );
        $file->setOriginalName($resolvedName);
        $this->em->flush();

        $folderId = $request->query->getInt('folderId') ?: (int) ($folder?->getId() ?? 0);

        return $this->respondChanged(
            $group,
            $user,
            $folderId,
            'file_renamed',
            extra: ['renamedFileName' => $resolvedName],
        );
    }

    #[Route('/{groupId}/files/{fileId}/content', name: 'spa_api_file_groups_file_content', requirements: ['groupId' => '\d+', 'fileId' => '\d+'], methods: ['GET'])]
    public function content(int $groupId, int $fileId, #[CurrentUser] ?User $user): Response
    {
        $user = $this->user($user);
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $file = $this->fileIn($group, $fileId);
        if ($file instanceof JsonResponse) {
            return $file;
        }
        $object = $this->storage->locate($file);
        if ($object === null) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        $ext = FileGroupStorage::extension($file->getStoredName());
        $disposition = isset(FileGroupStorage::IMAGES[$ext])
            ? ResponseHeaderBag::DISPOSITION_INLINE
            : ResponseHeaderBag::DISPOSITION_ATTACHMENT;
        $name = $file->getOriginalName();
        $stream = $object['Body'];
        $response = new StreamedResponse(static function () use ($stream): void {
            while (!$stream->eof()) {
                echo $stream->read(8192);
            }
        });
        if ($object['ContentLength'] !== null) {
            $response->headers->set('Content-Length', (string) $object['ContentLength']);
        }
        $response->headers->set(
            'Content-Type',
            (string) ($object['ContentType'] ?? FileGroupStorage::mime($file->getStoredName())),
        );
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $disposition,
            $name,
            preg_replace('/[^\x20-\x7e]|%/', '_', $name) ?? 'file',
        ));

        return $response;
    }

    #[Route('/{groupId}/transfer', name: 'spa_api_file_groups_transfer', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function transfer(int $groupId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $mode = $body['mode'] ?? null;
        if ($mode !== 'copy' && $mode !== 'move') {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $targetGroupId = $body['targetGroupId'] ?? null;
        if (!is_int($targetGroupId) || $targetGroupId <= 0) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $targetFolderId = 0;
        if (array_key_exists('targetFolderId', $body) && $body['targetFolderId'] !== null) {
            if (!is_int($body['targetFolderId']) || $body['targetFolderId'] < 0) {
                return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
            }
            $targetFolderId = $body['targetFolderId'];
        }
        $fileIds = $this->parsePositiveIntIds($body, 'fileIds');
        if ($fileIds instanceof JsonResponse) {
            return $fileIds;
        }
        $folderIds = $this->parsePositiveIntIds($body, 'folderIds');
        if ($folderIds instanceof JsonResponse) {
            return $folderIds;
        }
        if ($fileIds === [] && $folderIds === []) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $sourceFolderId = max(0, $request->query->getInt('folderId'));
        if (array_key_exists('sourceFolderId', $body) && $body['sourceFolderId'] !== null) {
            if (!is_int($body['sourceFolderId']) || $body['sourceFolderId'] < 0) {
                return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
            }
            $sourceFolderId = $body['sourceFolderId'];
        }

        $sourceGroup = $this->readable($groupId, $user);
        if ($sourceGroup instanceof JsonResponse) {
            return $sourceGroup;
        }
        if ($mode === 'move' && !$this->access->isOwner($sourceGroup, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }
        $targetGroup = $targetGroupId === $groupId ? $sourceGroup : $this->readable($targetGroupId, $user);
        if ($targetGroup instanceof JsonResponse) {
            return $targetGroup;
        }
        if (!$this->access->canUpload($targetGroup, $user)) {
            return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
        }

        $targetFolder = null;
        if ($targetFolderId > 0) {
            $foundTargetFolder = $this->folderIn($targetGroup, $targetFolderId);
            if ($foundTargetFolder instanceof JsonResponse) {
                return $foundTargetFolder;
            }
            $targetFolder = $foundTargetFolder;
        }

        /** @var array<int, FileGroupFolder> $selectedFoldersById */
        $selectedFoldersById = [];
        foreach ($folderIds as $fid) {
            $foundFolder = $this->folderIn($sourceGroup, $fid);
            if ($foundFolder instanceof JsonResponse) {
                return $foundFolder;
            }
            $selectedFoldersById[$fid] = $foundFolder;
        }

        /** @var array<int, FileGroupFile> $selectedFilesById */
        $selectedFilesById = [];
        foreach ($fileIds as $fid) {
            $foundFile = $this->fileIn($sourceGroup, $fid);
            if ($foundFile instanceof JsonResponse) {
                return $foundFile;
            }
            $selectedFilesById[$fid] = $foundFile;
        }

        // Важно: читаем папки DQL-запросом, не инициализируя $sourceGroup->getFolders() до flush() (orphanRemoval).
        /** @var list<FileGroupFolder> $sourceFolders */
        $sourceFolders = $folderIds !== []
            ? $this->em->createQueryBuilder()
                ->select('f')
                ->from(FileGroupFolder::class, 'f')
                ->where('f.group = :group')
                ->setParameter('group', $sourceGroup)
                ->orderBy('f.id', 'ASC')
                ->getQuery()
                ->getResult()
            : [];

        /** @var array<int, FileGroupFolder> $sourceFoldersById */
        $sourceFoldersById = [];
        /** @var array<int, list<FileGroupFolder>> $childrenByParentId */
        $childrenByParentId = [];
        foreach ($sourceFolders as $folder) {
            $id = (int) $folder->getId();
            $sourceFoldersById[$id] = $folder;
            $parentId = (int) ($folder->getParent()?->getId() ?? 0);
            $childrenByParentId[$parentId][] = $folder;
        }

        /** @var array<int, array<int, true>> $descendantsByRoot */
        $descendantsByRoot = [];
        foreach ($folderIds as $fid) {
            $descendantsByRoot[$fid] = $this->folderIdsUnderList($sourceFolders, $fid);
        }

        if ($targetGroupId === $groupId && $targetFolder !== null) {
            foreach ($folderIds as $fid) {
                if (isset($descendantsByRoot[$fid][$targetFolderId])) {
                    return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_LOOP], Response::HTTP_BAD_REQUEST);
                }
            }
        }

        /** @var list<FileGroupFolder> $topFolders */
        $topFolders = [];
        foreach ($folderIds as $fid) {
            $hasSelectedAncestor = false;
            foreach ($folderIds as $otherId) {
                if ($otherId !== $fid && isset($descendantsByRoot[$otherId][$fid])) {
                    $hasSelectedAncestor = true;
                    break;
                }
            }
            if (!$hasSelectedAncestor) {
                $topFolders[] = $selectedFoldersById[$fid];
            }
        }

        /** @var array<int, true> $allMovedSubtreeFolderIds */
        $allMovedSubtreeFolderIds = [];
        foreach ($topFolders as $topFolder) {
            $allMovedSubtreeFolderIds += $descendantsByRoot[(int) $topFolder->getId()];
        }

        /** @var list<FileGroupFile> $topFiles */
        $topFiles = [];
        foreach ($selectedFilesById as $file) {
            $parentFolderId = $file->getFolder()?->getId();
            if ($parentFolderId === null || !isset($allMovedSubtreeFolderIds[$parentFolderId])) {
                $topFiles[] = $file;
            }
        }

        $responseFolderId = $sourceFolderId;
        if ($mode === 'move' && $targetGroupId !== $groupId && $sourceFolderId > 0 && isset($allMovedSubtreeFolderIds[$sourceFolderId])) {
            foreach ($topFolders as $topFolder) {
                $topId = (int) $topFolder->getId();
                if (isset($descendantsByRoot[$topId][$sourceFolderId])) {
                    $responseFolderId = (int) ($topFolder->getParent()?->getId() ?? 0);
                    break;
                }
            }
        }

        $targetFolderKey = $targetFolder !== null ? (int) $targetFolder->getId() : null;
        if ($mode === 'move' && $targetGroupId === $groupId) {
            $topFolders = array_values(array_filter(
                $topFolders,
                static fn (FileGroupFolder $f): bool => $f->getParent()?->getId() !== $targetFolderKey,
            ));
            $topFiles = array_values(array_filter(
                $topFiles,
                static fn (FileGroupFile $f): bool => $f->getFolder()?->getId() !== $targetFolderKey,
            ));
            if ($topFolders === [] && $topFiles === []) {
                return $this->respond($sourceGroup, $user, $responseFolderId, Response::HTTP_OK, [
                    'mode' => $mode,
                    'targetGroupId' => $targetGroupId,
                    'targetFolderId' => $targetFolderKey,
                    'transferredCount' => 0,
                    'renamed' => [],
                ]);
            }
        }

        $excludeFolderIds = ($mode === 'move' && $targetGroupId === $groupId)
            ? array_map(static fn (FileGroupFolder $f): int => (int) $f->getId(), $topFolders)
            : [];
        $excludeFileIds = ($mode === 'move' && $targetGroupId === $groupId)
            ? array_map(static fn (FileGroupFile $f): int => (int) $f->getId(), $topFiles)
            : [];
        $takenFolderNames = $topFolders !== [] ? $this->targetFolderNamesDql($targetGroup, $targetFolder, $excludeFolderIds) : [];
        $takenFileNames = $topFiles !== [] ? $this->targetFileNamesDql($targetGroup, $targetFolder, $excludeFileIds) : [];

        /** @var list<string> $renamed */
        $renamed = [];

        if ($mode === 'copy') {
            /** @var array<int, list<FileGroupFile>> $filesByFolderId */
            $filesByFolderId = [];
            $subtreeFolderIds = array_keys($allMovedSubtreeFolderIds);
            if ($subtreeFolderIds !== []) {
                /** @var list<FileGroupFile> $subtreeFiles */
                $subtreeFiles = $this->em->createQueryBuilder()
                    ->select('f')
                    ->from(FileGroupFile::class, 'f')
                    ->where('f.group = :group')
                    ->andWhere('f.folder IN (:folderIds)')
                    ->setParameter('group', $sourceGroup)
                    ->setParameter('folderIds', $subtreeFolderIds)
                    ->orderBy('f.id', 'ASC')
                    ->getQuery()
                    ->getResult();
                foreach ($subtreeFiles as $subtreeFile) {
                    $fid = $subtreeFile->getFolder()?->getId();
                    if ($fid !== null) {
                        $filesByFolderId[$fid][] = $subtreeFile;
                    }
                }
            }

            $isTargetOwner = $this->access->isOwner($targetGroup, $user);
            /** @var list<FileGroupFile> $createdStorageFiles */
            $createdStorageFiles = [];

            foreach ($topFolders as $topFolder) {
                $originalName = $topFolder->getName();
                $resolvedName = UniqueFileName::resolveFolderName($originalName, $takenFolderNames);
                $takenFolderNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }

                $newRoot = new FileGroupFolder($targetGroup, $resolvedName, $targetFolder);
                $this->em->persist($newRoot);

                $stack = [[$topFolder, $newRoot]];
                while ($stack !== []) {
                    [$srcFolder, $dstFolder] = array_pop($stack);
                    $srcId = (int) $srcFolder->getId();

                    $takenChildFiles = [];
                    foreach ($filesByFolderId[$srcId] ?? [] as $srcFile) {
                        $childFileName = UniqueFileName::resolveFileName($srcFile->getOriginalName(), $takenChildFiles);
                        $takenChildFiles[] = $childFileName;
                        $err = $this->copyFileToTarget(
                            $srcFile,
                            $targetGroup,
                            $dstFolder,
                            $childFileName,
                            $user,
                            $isTargetOwner,
                            $createdStorageFiles,
                        );
                        if ($err instanceof JsonResponse) {
                            return $err;
                        }
                    }

                    $takenChildFolders = [];
                    foreach ($childrenByParentId[$srcId] ?? [] as $childSrcFolder) {
                        $childFolderName = UniqueFileName::resolveFolderName($childSrcFolder->getName(), $takenChildFolders);
                        $takenChildFolders[] = $childFolderName;
                        $childDstFolder = new FileGroupFolder($targetGroup, $childFolderName, $dstFolder);
                        $this->em->persist($childDstFolder);
                        $stack[] = [$childSrcFolder, $childDstFolder];
                    }
                }
            }

            foreach ($topFiles as $topFile) {
                $originalName = $topFile->getOriginalName();
                $resolvedName = UniqueFileName::resolveFileName($originalName, $takenFileNames);
                $takenFileNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }

                $err = $this->copyFileToTarget(
                    $topFile,
                    $targetGroup,
                    $targetFolder,
                    $resolvedName,
                    $user,
                    $isTargetOwner,
                    $createdStorageFiles,
                );
                if ($err instanceof JsonResponse) {
                    return $err;
                }
            }

            try {
                $this->em->flush();
            } catch (\Throwable $e) {
                $this->storage->deleteFiles($createdStorageFiles);
                throw $e;
            }

            $this->realtime->catalogChanged($targetGroup, $user, 'items_copied');
        } elseif ($targetGroupId === $groupId) {
            foreach ($topFolders as $topFolder) {
                $originalName = $topFolder->getName();
                $resolvedName = UniqueFileName::resolveFolderName($originalName, $takenFolderNames);
                $takenFolderNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }
                $topFolder->setParent($targetFolder);
                $topFolder->setName($resolvedName);
            }

            foreach ($topFiles as $topFile) {
                $originalName = $topFile->getOriginalName();
                $resolvedName = UniqueFileName::resolveFileName($originalName, $takenFileNames);
                $takenFileNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }
                $topFile->setFolder($targetFolder);
                $topFile->setOriginalName($resolvedName);
            }

            $this->em->flush();
            $this->realtime->catalogChanged($sourceGroup, $user, 'items_moved');
        } else {
            foreach ($topFolders as $topFolder) {
                $originalName = $topFolder->getName();
                $resolvedName = UniqueFileName::resolveFolderName($originalName, $takenFolderNames);
                $takenFolderNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }
                $topFolder->setParent($targetFolder);
                $topFolder->setName($resolvedName);
            }

            foreach (array_keys($allMovedSubtreeFolderIds) as $movedFolderId) {
                $sourceFoldersById[$movedFolderId]->setGroup($targetGroup);
            }

            /** @var list<FileGroupFile> $movedFiles */
            $movedFiles = $topFiles;
            $subtreeFolderIds = array_keys($allMovedSubtreeFolderIds);
            if ($subtreeFolderIds !== []) {
                /** @var list<FileGroupFile> $subtreeFiles */
                $subtreeFiles = $this->em->createQueryBuilder()
                    ->select('f')
                    ->from(FileGroupFile::class, 'f')
                    ->where('f.group = :group')
                    ->andWhere('f.folder IN (:folderIds)')
                    ->setParameter('group', $sourceGroup)
                    ->setParameter('folderIds', $subtreeFolderIds)
                    ->getQuery()
                    ->getResult();
                foreach ($subtreeFiles as $subtreeFile) {
                    $movedFiles[] = $subtreeFile;
                }
            }

            foreach ($topFiles as $topFile) {
                $originalName = $topFile->getOriginalName();
                $resolvedName = UniqueFileName::resolveFileName($originalName, $takenFileNames);
                $takenFileNames[] = $resolvedName;
                if ($resolvedName !== $originalName) {
                    $renamed[] = $resolvedName;
                }
                $topFile->setFolder($targetFolder);
                $topFile->setOriginalName($resolvedName);
            }

            $isTargetOwner = $this->access->isOwner($targetGroup, $user);
            $sourceReaderIds = [(int) $sourceGroup->getOwner()->getId()];
            foreach ($sourceGroup->getMembers() as $member) {
                $sourceReaderIds[] = (int) $member->getId();
            }
            $sourceReaderIds = array_values(array_unique($sourceReaderIds));

            foreach ($movedFiles as $movedFile) {
                $movedFile->setGroup($targetGroup);
                foreach ($movedFile->getWriters()->toArray() as $writer) {
                    $movedFile->removeWriter($writer);
                }
                if ($isTargetOwner) {
                    $movedFile->setUploadedBy(null);
                } else {
                    $movedFile->setUploadedBy($user);
                    $movedFile->addWriter($user);
                }
            }

            $this->em->flush();

            $auth = $this->authorizationHeader($request);
            $sourceGroupId = (int) $sourceGroup->getId();
            foreach ($movedFiles as $movedFile) {
                $movedFileId = (int) $movedFile->getId();
                if (FileGroupStorage::isExcalidraw($movedFile->getStoredName())) {
                    $this->excalidrawSessions->dropRoom($sourceGroupId, $movedFileId, $auth);
                } elseif (FileGroupStorage::documentType($movedFile->getStoredName()) !== null) {
                    $this->sessions->closeSession($movedFileId, $sourceReaderIds);
                }
            }

            $this->realtime->catalogChanged($sourceGroup, $user, 'items_moved');
            $this->realtime->catalogChanged($targetGroup, $user, 'items_moved');
        }

        return $this->respond($sourceGroup, $user, $responseFolderId, Response::HTTP_OK, [
            'mode' => $mode,
            'targetGroupId' => $targetGroupId,
            'targetFolderId' => $targetFolderKey,
            'transferredCount' => count($topFolders) + count($topFiles),
            'renamed' => $renamed,
        ]);
    }

    #[Route('/{groupId}/files/{fileId}/writers', name: 'spa_api_file_groups_file_writers', requirements: ['groupId' => '\d+', 'fileId' => '\d+'], methods: ['PUT'])]
    public function writers(int $groupId, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $user = $this->user($user);
        $group = $this->manageable($groupId, $user);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        $locked = $this->personalLocked($group);
        if ($locked instanceof JsonResponse) {
            return $locked;
        }
        $file = $this->fileIn($group, $fileId);
        if ($file instanceof JsonResponse) {
            return $file;
        }
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $ids = $body['userIds'] ?? null;
        if (!is_array($ids)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $wanted = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
            }
            $memberId = (int) $id;
            if ($group->getOwner()->getId() === $memberId) {
                return $this->json(['error' => SpaApiError::FILE_GROUP_OWNER_NOT_MEMBER], Response::HTTP_BAD_REQUEST);
            }
            $member = $this->member($group, $memberId);
            if (!$member instanceof User) {
                return $this->json(['error' => SpaApiError::FILE_GROUP_MEMBER_NOT_FOUND], Response::HTTP_BAD_REQUEST);
            }
            $wanted[$memberId] = $member;
        }
        $author = $file->getUploadedBy();
        if ($author instanceof User) {
            $authorMember = $this->member($group, (int) $author->getId());
            if ($authorMember instanceof User) {
                $wanted[(int) $authorMember->getId()] = $authorMember;
            }
        }
        $before = [];
        foreach ($file->getWriters() as $writer) {
            $before[(int) $writer->getId()] = $writer;
        }
        $removedIds = [];
        $isExcalidraw = FileGroupStorage::isExcalidraw($file->getStoredName());
        foreach ($before as $writerId => $writer) {
            if (!isset($wanted[$writerId])) {
                $file->removeWriter($writer);
                $removedIds[] = $writerId;
                if (!$isExcalidraw) {
                    $this->sessions->dropUser((int) $file->getId(), $writerId);
                }
            }
        }
        foreach ($wanted as $member) {
            $file->addWriter($member);
        }
        $this->em->flush();
        if ($isExcalidraw && $removedIds !== []) {
            $this->excalidrawSessions->dropUsers($groupId, $fileId, $removedIds, $this->authorizationHeader($request));
        }

        foreach ($wanted as $memberId => $member) {
            if (!isset($before[$memberId])) {
                $this->realtime->notifyWriterGranted($group, $user, $member, $file);
            }
        }
        foreach ($before as $memberId => $member) {
            if (!isset($wanted[$memberId])) {
                $this->realtime->notifyWriterRevoked($group, $user, $member, $file);
            }
        }

        return $this->respondChanged(
            $group,
            $user,
            $request->query->getInt('folderId') ?: (int) ($file->getFolder()?->getId() ?? 0),
            'writers_changed',
        );
    }

    private function user(?User $user): User
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function readable(int $groupId, User $user): FileGroup|JsonResponse
    {
        $group = $this->em->find(FileGroup::class, $groupId);
        if (!$group instanceof FileGroup || !$this->access->canRead($group, $user)) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $group;
    }

    private function manageable(int $groupId, User $user): FileGroup|JsonResponse
    {
        $group = $this->readable($groupId, $user);
        if ($group instanceof JsonResponse || $this->access->canManage($group, $user)) {
            return $group;
        }

        return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
    }

    /** Личный каталог «Мои файлы» не шарится, не переименовывается и не удаляется. */
    private function personalLocked(FileGroup $group): ?JsonResponse
    {
        if (!$group->isPersonal()) {
            return null;
        }

        return $this->json(['error' => SpaApiError::ACCESS_DENIED], Response::HTTP_FORBIDDEN);
    }

    private function ensurePersonalGroup(User $user): FileGroup
    {
        $repo = $this->em->getRepository(FileGroup::class);
        $group = $repo->findOneBy([
            'owner' => $user,
            'personal' => true,
        ]);
        if ($group instanceof FileGroup) {
            if ($group->getName() === 'Офис') {
                $group->setName('Мои файлы');
                $this->em->flush();
            }

            return $group;
        }

        // Частичный индекс uniq_file_group_personal_owner: ON CONFLICT защищает от гонки при одновременном первом заходе.
        $this->em->getConnection()->executeStatement(
            'INSERT INTO file_group (name, owner_id, personal, created_at) VALUES (:name, :ownerId, true, :createdAt) ON CONFLICT (owner_id) WHERE personal DO NOTHING',
            [
                'name' => 'Мои файлы',
                'ownerId' => (int) $user->getId(),
                'createdAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        $group = $repo->findOneBy([
            'owner' => $user,
            'personal' => true,
        ]);
        if (!$group instanceof FileGroup) {
            throw new \RuntimeException('Personal file group could not be initialized.');
        }

        return $group;
    }

    private function templateBytes(string $template, ?User $author): ?string
    {
        $director = $this->users->findOneBy(['profession' => 'Генеральный директор', 'dismissalDate' => null]);
        $path = DocxBlank::create($template, $author, $director);
        if ($path === null) {
            return null;
        }
        try {
            $bytes = @file_get_contents($path);

            return $bytes === false ? null : $bytes;
        } finally {
            @unlink($path);
        }
    }

    private function folderIn(FileGroup $group, int $folderId): FileGroupFolder|JsonResponse
    {
        $folder = $this->em->find(FileGroupFolder::class, $folderId);
        if (!$folder instanceof FileGroupFolder || $folder->getGroup()->getId() !== $group->getId()) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FOLDER_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $folder;
    }

    private function fileIn(FileGroup $group, int $fileId): FileGroupFile|JsonResponse
    {
        $file = $this->em->find(FileGroupFile::class, $fileId);
        if (!$file instanceof FileGroupFile || $file->getGroup()->getId() !== $group->getId()) {
            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }

        return $file;
    }

    private function member(FileGroup $group, int $userId): ?User
    {
        foreach ($group->getMembers() as $member) {
            if ($member->getId() === $userId) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function respond(FileGroup $group, User $user, int $folderId, int $status = 200, array $extra = []): JsonResponse
    {
        $payload = $this->detail($group, $user, $folderId);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        return $this->json([...$payload, ...$extra], $status);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function respondChanged(
        FileGroup $group,
        User $actor,
        int $folderId,
        string $event,
        int $status = 200,
        array $extra = [],
    ): JsonResponse {
        $this->realtime->catalogChanged($group, $actor, $event);

        return $this->respond($group, $actor, $folderId, $status, $extra);
    }

    /** @return array<string, mixed>|JsonResponse */
    private function detail(FileGroup $group, User $user, int $folderId): array|JsonResponse
    {
        $current = null;
        if ($folderId > 0) {
            $found = $this->folderIn($group, $folderId);
            if ($found instanceof JsonResponse) {
                return $found;
            }
            $current = $found;
        }
        // Дерево целиком: сайд-панель показывает структуру, а не только текущую папку.
        /** @var list<FileGroupFolder> $folderRows */
        $folderRows = $this->em->createQueryBuilder()
            ->select('folder')
            ->from(FileGroupFolder::class, 'folder')
            ->where('folder.group = :group')
            ->setParameter('group', $group)
            ->getQuery()
            ->getResult();
        $folders = [];
        foreach ($folderRows as $folder) {
            $folders[] = [
                'id' => (int) $folder->getId(),
                'name' => $folder->getName(),
                'parentId' => $folder->getParent() !== null ? (int) $folder->getParent()->getId() : null,
            ];
        }
        /** @var list<FileGroupFile> $fileRows */
        $fileRows = $this->em->createQueryBuilder()
            ->select('f', 'u', 'w')
            ->from(FileGroupFile::class, 'f')
            ->leftJoin('f.uploadedBy', 'u')
            ->leftJoin('f.writers', 'w')
            ->where('f.group = :group')
            ->setParameter('group', $group)
            ->getQuery()
            ->getResult();
        $files = [];
        foreach ($fileRows as $file) {
            $writers = [];
            foreach ($file->getWriters() as $writer) {
                $writers[] = $this->access->presentUser($writer);
            }
            usort($writers, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['fullName']), mb_strtolower($b['fullName'])));
            $author = $file->getUploadedBy();
            $files[] = [
                'id' => (int) $file->getId(),
                'name' => $file->getOriginalName(),
                'size' => $file->getSize(),
                'canWrite' => $this->access->canWrite($file, $user),
                'canRename' => $this->access->canRenameFile($file, $user),
                'folderId' => $file->getFolder() !== null ? (int) $file->getFolder()->getId() : null,
                'authorId' => $author instanceof User ? (int) $author->getId() : null,
                'writers' => $writers,
                'previewUrl' => $this->imageUrls->previewUrl($file->getOriginalName(), $file->getStoredName()),
            ];
        }
        $byName = static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name']));
        usort($folders, $byName);
        usort($files, $byName);
        $members = [];
        foreach ($group->getMembers() as $member) {
            $row = $this->access->presentUser($member);
            $row['canUpload'] = $group->getUploaders()->contains($member);
            $members[] = $row;
        }
        usort($members, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['fullName']), mb_strtolower($b['fullName'])));

        return [
            'group' => [
                'id' => (int) $group->getId(),
                'name' => $group->getName(),
                'isOwner' => $this->access->isOwner($group, $user),
                'canUpload' => $this->access->canUpload($group, $user),
                'owner' => $this->access->presentUser($group->getOwner()),
                'createdAt' => $group->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'personal' => $group->isPersonal(),
            ],
            'folderId' => $current?->getId(),
            'breadcrumbs' => $this->breadcrumbs($current),
            'folders' => $folders,
            'files' => $files,
            'members' => $members,
        ];
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function breadcrumbs(?FileGroupFolder $folder): array
    {
        $chain = [];
        $seen = [];
        $current = $folder;
        while ($current instanceof FileGroupFolder) {
            $id = (int) $current->getId();
            if (isset($seen[$id]) || count($chain) > 32) {
                break;
            }
            $seen[$id] = true;
            array_unshift($chain, ['id' => $id, 'name' => $current->getName()]);
            $current = $current->getParent();
        }

        return $chain;
    }

    /**
     * @param list<FileGroup> $groups
     *
     * @return array<int, int>
     */
    private function folderCountsByGroup(array $groups): array
    {
        if ($groups === []) {
            return [];
        }
        /** @var list<array{groupId: int|string, cnt: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(f.group) AS groupId', 'COUNT(f.id) AS cnt')
            ->from(FileGroupFolder::class, 'f')
            ->where('f.group IN (:groups)')
            ->setParameter('groups', $groups)
            ->groupBy('f.group')
            ->getQuery()
            ->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['groupId']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     isOwner: bool,
     *     canUpload: bool,
     *     personal: bool,
     *     memberCount: int,
     *     folderCount: int,
     *     createdAt: string,
     *     owner: array{id: int, fullName: string}
     * }
     */
    private function summary(FileGroup $group, User $user, ?int $folderCount = null): array
    {
        return [
            'id' => (int) $group->getId(),
            'name' => $group->getName(),
            'isOwner' => $this->access->isOwner($group, $user),
            'canUpload' => $this->access->canUpload($group, $user),
            'personal' => $group->isPersonal(),
            'memberCount' => $group->getMembers()->count(),
            'folderCount' => $folderCount ?? $group->getFolders()->count(),
            'createdAt' => $group->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'owner' => $this->access->presentUser($group->getOwner()),
        ];
    }

    private function deleteFolderTree(FileGroup $group, FileGroupFolder $root, string $authorizationHeader): void
    {
        $ids = $this->folderIdsUnder($group, (int) $root->getId());
        $files = [];
        $groupId = (int) $group->getId();
        foreach ($group->getFiles() as $file) {
            $folderId = $file->getFolder()?->getId();
            if ($folderId !== null && isset($ids[$folderId])) {
                if (FileGroupStorage::isExcalidraw($file->getStoredName())) {
                    $this->excalidrawSessions->dropRoom($groupId, (int) $file->getId(), $authorizationHeader);
                }
                $files[] = $file;
                $this->em->remove($file);
            }
        }
        $pending = [];
        foreach ($group->getFolders() as $folder) {
            $id = (int) $folder->getId();
            if (isset($ids[$id])) {
                $pending[$id] = $folder;
            }
        }
        $guard = 0;
        while ($pending !== [] && $guard < 1000) {
            ++$guard;
            $leaves = [];
            foreach ($pending as $id => $folder) {
                $hasChild = false;
                foreach ($pending as $otherId => $other) {
                    if ($otherId !== $id && $other->getParent()?->getId() === $id) {
                        $hasChild = true;
                        break;
                    }
                }
                if (!$hasChild) {
                    $leaves[$id] = $folder;
                }
            }
            if ($leaves === []) {
                break;
            }
            foreach ($leaves as $id => $folder) {
                $this->em->remove($folder);
                unset($pending[$id]);
            }
        }
        $this->em->flush();
        $this->storage->deleteFiles($files);
    }

    /** @return array<int, true> */
    private function folderIdsUnder(FileGroup $group, int $rootId): array
    {
        return $this->folderIdsUnderList($group->getFolders()->toArray(), $rootId);
    }

    /**
     * @param iterable<FileGroupFolder> $folders
     *
     * @return array<int, true>
     */
    private function folderIdsUnderList(iterable $folders, int $rootId): array
    {
        $children = [];
        foreach ($folders as $folder) {
            $parentId = (int) ($folder->getParent()?->getId() ?? 0);
            $children[$parentId][] = (int) $folder->getId();
        }
        $ids = [];
        $stack = [$rootId];
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($ids[$id])) {
                continue;
            }
            $ids[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<int>|JsonResponse
     */
    private function parsePositiveIntIds(array $body, string $key): array|JsonResponse
    {
        if (!array_key_exists($key, $body)) {
            return [];
        }
        $raw = $body[$key];
        if (!is_array($raw) || !array_is_list($raw)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }
        $ids = [];
        foreach ($raw as $item) {
            if (!is_int($item) || $item <= 0) {
                return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
            }
            $ids[] = $item;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $excludeIds
     *
     * @return list<string>
     */
    private function targetFolderNamesDql(FileGroup $group, ?FileGroupFolder $parent, array $excludeIds = []): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('f.name')
            ->from(FileGroupFolder::class, 'f')
            ->where('f.group = :group')
            ->setParameter('group', $group);
        if ($parent !== null) {
            $qb->andWhere('f.parent = :parent')->setParameter('parent', $parent);
        } else {
            $qb->andWhere('f.parent IS NULL');
        }
        if ($excludeIds !== []) {
            $qb->andWhere('f.id NOT IN (:excludeIds)')->setParameter('excludeIds', $excludeIds);
        }

        /** @var list<array{name: string}> $rows */
        $rows = $qb->getQuery()->getScalarResult();

        return array_column($rows, 'name');
    }

    /**
     * @param list<int> $excludeIds
     *
     * @return list<string>
     */
    private function targetFileNamesDql(FileGroup $group, ?FileGroupFolder $folder, array $excludeIds = []): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('f.originalName')
            ->from(FileGroupFile::class, 'f')
            ->where('f.group = :group')
            ->setParameter('group', $group);
        if ($folder !== null) {
            $qb->andWhere('f.folder = :folder')->setParameter('folder', $folder);
        } else {
            $qb->andWhere('f.folder IS NULL');
        }
        if ($excludeIds !== []) {
            $qb->andWhere('f.id NOT IN (:excludeIds)')->setParameter('excludeIds', $excludeIds);
        }

        /** @var list<array{originalName: string}> $rows */
        $rows = $qb->getQuery()->getScalarResult();

        return array_column($rows, 'originalName');
    }

    /**
     * @param list<FileGroupFile> $createdStorageFiles
     */
    private function copyFileToTarget(
        FileGroupFile $sourceFile,
        FileGroup $targetGroup,
        ?FileGroupFolder $destFolder,
        string $name,
        User $actor,
        bool $isTargetOwner,
        array &$createdStorageFiles,
    ): ?JsonResponse {
        try {
            $copy = $this->storage->copy($sourceFile, $targetGroup, $name, $destFolder);
        } catch (\RuntimeException) {
            $this->storage->deleteFiles($createdStorageFiles);

            return $this->json(['error' => SpaApiError::FILE_GROUP_EDITOR_FAILED], Response::HTTP_BAD_GATEWAY);
        }
        if ($copy === null) {
            $this->storage->deleteFiles($createdStorageFiles);

            return $this->json(['error' => SpaApiError::FILE_GROUP_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND);
        }
        $createdStorageFiles[] = $copy;
        if (!$isTargetOwner) {
            $copy->setUploadedBy($actor);
            $copy->addWriter($actor);
        }
        $this->em->persist($copy);

        return null;
    }

    /** @return array<string, mixed>|JsonResponse */
    private function jsonBody(Request $request): array|JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => SpaApiError::INVALID_JSON], Response::HTTP_BAD_REQUEST);
        }

        return $data;
    }

    private function cleanName(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $name = trim($value);
        if ($name === '' || mb_strlen($name) > 255) {
            return null;
        }

        return $name;
    }

    /** @return list<string> */
    private function siblingFolderNames(FileGroup $group, ?FileGroupFolder $parent, ?int $exceptFolderId = null): array
    {
        $parentId = $parent?->getId();
        $names = [];
        foreach ($group->getFolders() as $folder) {
            if ($exceptFolderId !== null && $folder->getId() === $exceptFolderId) {
                continue;
            }
            if ($folder->getParent()?->getId() === $parentId) {
                $names[] = $folder->getName();
            }
        }

        return $names;
    }

    private function folderNameTaken(FileGroup $group, ?FileGroupFolder $parent, string $name, ?int $exceptFolderId = null): bool
    {
        $needle = mb_strtolower(trim($name));
        foreach ($this->siblingFolderNames($group, $parent, $exceptFolderId) as $existing) {
            if (mb_strtolower(trim($existing)) === $needle) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function siblingFileNames(FileGroup $group, ?FileGroupFolder $folder, ?int $exceptFileId = null): array
    {
        $folderId = $folder?->getId();
        $names = [];
        foreach ($group->getFiles() as $file) {
            if ($exceptFileId !== null && $file->getId() === $exceptFileId) {
                continue;
            }
            if ($file->getFolder()?->getId() === $folderId) {
                $names[] = $file->getOriginalName();
            }
        }

        return $names;
    }

    private function createdFileName(mixed $value, string $format): ?string
    {
        return UniqueFileName::sanitizeFileName($value, $format);
    }

    private function authorizationHeader(Request $request): string
    {
        return trim((string) $request->headers->get('Authorization', ''));
    }

    private function originalName(UploadedFile $upload): ?string
    {
        return UniqueFileName::sanitizeFileName($upload->getClientOriginalName());
    }
}
