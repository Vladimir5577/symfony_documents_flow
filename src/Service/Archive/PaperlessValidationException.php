<?php

declare(strict_types=1);

namespace App\Service\Archive;

/**
 * Paperless ответил 400: не прошла валидация (тег с таким именем уже есть,
 * несуществующий тип документа и т.п.). Тело ответа — его JSON с полями ошибок.
 */
final class PaperlessValidationException extends PaperlessException
{
    public function __construct(public readonly string $body)
    {
        parent::__construct('Paperless отклонил данные: ' . $body);
    }
}
