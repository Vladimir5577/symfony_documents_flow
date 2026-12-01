<?php

declare(strict_types=1);

namespace App\Service\Archive;

use App\Entity\Archive\ArchiveGroup;
use App\Entity\Archive\ArchiveMember;
use App\Entity\Archive\ArchiveUpload;
use App\Entity\User\User;
use App\Enum\Archive\ArchiveRole;

/**
 * Форма ответов архива. Документы приходят из Paperless массивами — здесь их поля
 * переводятся в наши имена, чтобы фронт не зависел от API Paperless.
 */
final class ArchivePresenter
{
    private const DATE_TIME_FORMAT = 'Y-m-d\TH:i:s';

    /**
     * @param ArchiveRole|null $role null — админ архива, не участник группы
     *
     * @return array<string, mixed>
     */
    public function presentGroup(ArchiveGroup $group, ?ArchiveRole $role = null): array
    {
        return [
            'id' => $group->getId(),
            'name' => $group->getName(),
            'myRole' => $role?->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentMember(ArchiveMember $member): array
    {
        return [
            'id' => $member->getId(),
            'user' => $this->presentUser($member->getUser()),
            'role' => $member->getRole()->value,
            'roleLabel' => $member->getRole()->getLabel(),
        ];
    }

    /**
     * @param array<string, mixed> $doc документ из Paperless
     *
     * @return array<string, mixed>
     */
    public function presentDocument(array $doc, ?ArchiveUpload $upload): array
    {
        $highlights = $doc['__search_hit__']['highlights'] ?? '';

        return [
            'id' => (int) $doc['id'],
            'title' => (string) ($doc['title'] ?? ''),
            'created' => isset($doc['created']) ? substr((string) $doc['created'], 0, 10) : null,
            'added' => $doc['added'] ?? null,
            'documentTypeId' => $doc['document_type'] ?? null,
            'tagIds' => array_map('intval', $doc['tags'] ?? []),
            'originalFileName' => $doc['original_file_name'] ?? null,
            'mimeType' => $doc['mime_type'] ?? null,
            'pageCount' => $doc['page_count'] ?? null,
            // Архивная PDF-копия есть — значит, есть и просмотр в браузере.
            'hasPreview' => ($doc['archived_file_name'] ?? null) !== null || ($doc['mime_type'] ?? null) === 'application/pdf',
            'snippet' => is_string($highlights) && $highlights !== '' ? $this->snippet($highlights) : null,
            'uploadedBy' => $upload?->getUser() !== null ? $this->presentUser($upload->getUser()) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentUpload(ArchiveUpload $upload): array
    {
        return [
            'id' => $upload->getId(),
            'fileName' => $upload->getOriginalName(),
            'status' => $upload->isPending() ? 'pending' : ($upload->getDocumentId() !== null ? 'done' : 'failed'),
            'documentId' => $upload->getDocumentId(),
            'error' => $upload->getError(),
            'uploadedBy' => $upload->getUser() !== null ? $this->presentUser($upload->getUser()) : null,
            'createdAt' => $upload->getCreatedAt()?->format(self::DATE_TIME_FORMAT),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentUser(User $user): array
    {
        return [
            'id' => $user->getId(),
            'lastname' => $user->getLastname() ?? '-',
            'firstname' => $user->getFirstname() ?? '-',
            'patronymic' => $user->getPatronymic() ?? '-',
            'login' => $user->getLogin(),
        ];
    }

    /**
     * Фрагмент найденного текста. Paperless отдаёт HTML с <b> вокруг совпадений —
     * разбираем его в куски, чтобы фронт рисовал их без innerHTML.
     *
     * @return list<array{text: string, match: bool}>
     */
    public function snippet(string $html): array
    {
        $parts = preg_split('#(<b>.*?</b>)#s', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        $segments = [];
        foreach ($parts as $part) {
            $match = str_starts_with($part, '<b>');
            $text = html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5);
            if ($text !== '') {
                $segments[] = ['text' => $text, 'match' => $match];
            }
        }

        return $segments;
    }
}
