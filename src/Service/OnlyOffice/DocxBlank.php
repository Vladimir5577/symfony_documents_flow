<?php

declare(strict_types=1);

namespace App\Service\OnlyOffice;

use App\Entity\User\User;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * Готовые docx-бланки с подстановкой реквизитов руководителя и автора.
 * Вызывающий удаляет временный путь.
 */
final class DocxBlank
{
    private const DEFAULT_DIRECTOR_IOF = 'И.В. Ширяев';
    private const DEFAULT_DIRECTOR_FIO_DAT = 'Ширяеву И.В.';
    private const BLANK_SHORT = '_______________';
    private const BLANK_PROFESSION = '______________________';
    private const BLANK_LONG = '______________________________';
    private const BLANK_NOTE_LINE = '_______________';
    private const BLANK_DATE_WORDS = '«____» ________ 202__ г.';
    private const BLANK_DATE_NUMERIC = '____________';

    /** @var array<int, string> */
    private const MONTHS_GENITIVE = [
        1 => 'января',
        2 => 'февраля',
        3 => 'марта',
        4 => 'апреля',
        5 => 'мая',
        6 => 'июня',
        7 => 'июля',
        8 => 'августа',
        9 => 'сентября',
        10 => 'октября',
        11 => 'ноября',
        12 => 'декабря',
    ];

    /** @var array<string, array{file: string, type: string}> */
    private const TEMPLATES = [
        'order' => ['file' => 'order.docx', 'type' => 'Приказ'],
        'protocol' => ['file' => 'protocol.docx', 'type' => 'Протокол'],
        'directive' => ['file' => 'directive.docx', 'type' => 'Распоряжение'],
        'decision' => ['file' => 'decision.docx', 'type' => 'Решение'],
        'contract' => ['file' => 'contract.docx', 'type' => 'Договор'],
        'letter' => ['file' => 'letter.docx', 'type' => 'Письмо'],
        'service-note' => ['file' => 'service-note.docx', 'type' => 'Служебная записка'],
        'report-note' => ['file' => 'report-note.docx', 'type' => 'Докладная записка'],
    ];

    public static function documentType(string $template): ?string
    {
        return self::TEMPLATES[$template]['type'] ?? null;
    }

    public static function create(string $template, ?User $author = null, ?User $director = null): ?string
    {
        $file = self::TEMPLATES[$template]['file'] ?? null;
        if ($file === null) {
            return null;
        }
        $source = __DIR__ . '/' . $file;
        if (!is_file($source)) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            return null;
        }
        $target = $path . '.docx';
        if (!@rename($path, $target)) {
            @unlink($path);

            return null;
        }

        $values = self::buildValues($template, $author, $director);
        if ($values === []) {
            if (!@copy($source, $target)) {
                @unlink($target);

                return null;
            }

            return $target;
        }

        $prevEscaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            $processor = new TemplateProcessor($source);
            $processor->setValues($values);
            $processor->saveAs($target);
        } catch (\Throwable) {
            @unlink($target);

            return null;
        } finally {
            Settings::setOutputEscapingEnabled($prevEscaping);
        }

        return $target;
    }

    /**
     * @return array<string, string>
     */
    private static function buildValues(string $template, ?User $author, ?User $director): array
    {
        $directorIof = $director !== null ? (self::formatIof($director) ?: self::DEFAULT_DIRECTOR_IOF) : self::DEFAULT_DIRECTOR_IOF;
        $directorFioDat = $director !== null ? (self::formatFioDative($director) ?: self::DEFAULT_DIRECTOR_FIO_DAT) : self::DEFAULT_DIRECTOR_FIO_DAT;

        $isNote = $template === 'service-note' || $template === 'report-note';
        $authorIofBlank = $isNote ? self::BLANK_NOTE_LINE : self::BLANK_SHORT;
        $authorFioBlank = self::BLANK_LONG;
        $authorProfessionBlank = self::BLANK_PROFESSION;

        $authorIof = $author !== null ? (self::formatIof($author) ?: $authorIofBlank) : $authorIofBlank;
        $authorFio = $author !== null ? (self::formatFio($author) ?: $authorFioBlank) : $authorFioBlank;
        $profession = $author !== null ? trim((string) $author->getProfession()) : '';
        $authorProfession = $profession !== '' ? $profession : $authorProfessionBlank;
        $phone = $author !== null ? trim((string) $author->getPhone()) : '';
        $authorPhone = $phone !== '' ? $phone : self::BLANK_LONG;

        $now = new \DateTimeImmutable('now');
        $dateWords = $author !== null ? self::formatDateWords($now) : self::BLANK_DATE_WORDS;
        $dateNumeric = $author !== null ? $now->format('d.m.Y') : self::BLANK_DATE_NUMERIC;

        return [
            'director_iof' => $directorIof,
            'director_fio_dat' => $directorFioDat,
            'author_iof' => $authorIof,
            'author_fio' => $authorFio,
            'author_profession' => $authorProfession,
            'author_phone' => $authorPhone,
            'date_words' => $dateWords,
            'date_numeric' => $dateNumeric,
        ];
    }

    private static function formatDateWords(\DateTimeImmutable $date): string
    {
        $day = $date->format('d');
        $month = self::MONTHS_GENITIVE[(int) $date->format('n')] ?? $date->format('m');
        $year = $date->format('Y');

        return sprintf('«%s» %s %s г.', $day, $month, $year);
    }

    /** «И.О. Фамилия» — формат подписи и грифа утверждения по инструкции. */
    private static function formatIof(User $user): string
    {
        $lastname = trim((string) $user->getLastname());
        $initials = self::initials($user);
        if ($lastname === '' && $initials === '') {
            return '';
        }

        return trim($initials . ' ' . $lastname);
    }

    /** «Фамилия И.О.» — формат строки исполнителя и адресата по инструкции. */
    private static function formatFio(User $user): string
    {
        $lastname = trim((string) $user->getLastname());
        $initials = self::initials($user);
        if ($lastname === '' && $initials === '') {
            return '';
        }

        return trim($lastname . ' ' . $initials);
    }

    private static function formatFioDative(User $user): string
    {
        $lastname = trim((string) $user->getLastname());
        $initials = self::initials($user);
        if ($lastname === '') {
            return '';
        }

        return trim(self::declineSurnameDative($lastname) . ' ' . $initials);
    }

    private static function initials(User $user): string
    {
        $first = trim((string) $user->getFirstname());
        $patronymic = trim((string) $user->getPatronymic());
        $result = '';
        if ($first !== '') {
            $result .= mb_strtoupper(mb_substr($first, 0, 1)) . '.';
        }
        if ($patronymic !== '') {
            $result .= mb_strtoupper(mb_substr($patronymic, 0, 1)) . '.';
        }

        return $result;
    }

    private static function declineSurnameDative(string $lastname): string
    {
        $lower = mb_strtolower($lastname);
        if (
            str_ends_with($lower, 'ов')
            || str_ends_with($lower, 'ев')
            || str_ends_with($lower, 'ёв')
            || str_ends_with($lower, 'ин')
            || str_ends_with($lower, 'ын')
        ) {
            return $lastname . 'у';
        }
        if (str_ends_with($lower, 'ова') || str_ends_with($lower, 'ева') || str_ends_with($lower, 'ина')) {
            return mb_substr($lastname, 0, -1) . 'ой';
        }
        if (str_ends_with($lower, 'ая')) {
            return mb_substr($lastname, 0, -2) . 'ой';
        }
        if (str_ends_with($lower, 'ий') || str_ends_with($lower, 'ый') || str_ends_with($lower, 'ой')) {
            return mb_substr($lastname, 0, -2) . 'ому';
        }
        if (str_ends_with($lower, 'ия')) {
            return mb_substr($lastname, 0, -1) . 'и';
        }
        if (str_ends_with($lower, 'а') || str_ends_with($lower, 'я')) {
            return mb_substr($lastname, 0, -1) . 'е';
        }

        return $lastname;
    }
}
