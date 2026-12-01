<?php

declare(strict_types=1);

namespace App\Service\Archive;

/** Paperless недоступен или ответил неожиданно — для клиента это 502. */
class PaperlessException extends \RuntimeException
{
}
