<?php

declare(strict_types=1);

namespace App\Enum\Archive;

/**
 * Роль участника в группе архива. Удаление документов и состав групп — только у
 * ROLE_ARCHIVE_ADMIN, сюда не входят.
 */
enum ArchiveRole: string
{
    case READER = 'reader';
    case EDITOR = 'editor';

    public function getLabel(): string
    {
        return match ($this) {
            self::READER => 'Читатель',
            self::EDITOR => 'Сотрудник',
        };
    }
}
