<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Единая санитизация и подбор свободного имени («имя (1).ext», «Папка (1)»)
 * для документооборота и общих каталогов.
 */
final class UniqueFileName
{
    public const MAX_LENGTH = 255;

    /** @var list<string> */
    private const PROTECTED_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'pdf', 'excalidraw'];

    /**
     * Убирает запрещённые символы пути и обрезает имя до $maxLength, сохраняя расширение.
     */
    public static function sanitizeFileName(
        mixed $value,
        ?string $forceExtension = null,
        int $maxLength = self::MAX_LENGTH,
    ): ?string {
        if (!is_string($value) || $maxLength < 1) {
            return null;
        }

        $name = str_replace(["\0", '/', '\\', "\r", "\n"], '', $value);
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }

        if ($forceExtension !== null && $forceExtension !== '') {
            $ext = strtolower($forceExtension);
            $suffix = '.' . $ext;
            if (str_ends_with(strtolower($name), $suffix)) {
                $stem = trim(substr($name, 0, -strlen($suffix)));
            } else {
                $stem = $name;
            }
            if ($stem === '' || $stem === '.' || $stem === '..') {
                return null;
            }
            $maxStem = $maxLength - mb_strlen($suffix);
            if ($maxStem < 1) {
                return null;
            }
            if (mb_strlen($stem) > $maxStem) {
                $stem = mb_substr($stem, 0, $maxStem);
            }

            return $stem . $suffix;
        }

        if (mb_strlen($name) > $maxLength) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (strlen($ext) > 20 || preg_match('/^[a-z0-9]+$/', $ext) !== 1) {
                $ext = '';
            }
            $suffix = $ext === '' ? '' : '.' . $ext;
            $maxStem = max(1, $maxLength - mb_strlen($suffix));
            $stem = pathinfo($name, PATHINFO_FILENAME);
            if ($stem === '') {
                $stem = $name;
                $suffix = '';
                $maxStem = $maxLength;
            }
            $name = mb_substr($stem, 0, $maxStem) . $suffix;
        }

        return $name;
    }

    /**
     * Имя при переименовании файла с сохранением расширения объекта в хранилище.
     * null — пусто, служебные символы или попытка сменить защищённое расширение (docx/xlsx/pptx/pdf/excalidraw).
     */
    public static function renameWithStoredExtension(
        mixed $requested,
        string $storedName,
        int $maxLength = self::MAX_LENGTH,
    ): ?string {
        if (!is_string($requested) || $maxLength < 1) {
            return null;
        }

        $name = trim($requested);
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }
        if (preg_match('/[\x00-\x1f\\\\\/]/', $name) === 1) {
            return null;
        }

        $storedExt = strtolower(pathinfo($storedName, PATHINFO_EXTENSION));
        $suffix = $storedExt === '' ? '' : '.' . $storedExt;
        if ($storedExt !== '' && str_ends_with(strtolower($name), $suffix)) {
            $stem = rtrim(substr($name, 0, -strlen($suffix)));
        } else {
            $stem = $name;
        }

        if ($stem === '' || $stem === '.' || $stem === '..') {
            return null;
        }

        $dot = strrpos($stem, '.');
        if ($dot !== false && $dot > 0) {
            $ext = strtolower(substr($stem, $dot + 1));
            if (in_array($ext, self::PROTECTED_EXTENSIONS, true) && $ext !== $storedExt) {
                return null;
            }
        }

        $maxStem = $maxLength - mb_strlen($suffix);
        if ($maxStem < 1 || mb_strlen($stem) > $maxStem) {
            return null;
        }

        return $stem . $suffix;
    }

    /**
     * Подбирает свободное имя файла: «имя (1).ext», «имя (2).ext».
     *
     * @param iterable<string> $takenNames
     * @param bool             $ignoreExtension true — конфликт по базовому имени без расширения (документооборот);
     *                                          false — конфликт только при совпадении имени с расширением (общие каталоги).
     */
    public static function resolveFileName(
        string $requested,
        iterable $takenNames,
        bool $ignoreExtension = false,
        int $maxLength = self::MAX_LENGTH,
    ): string {
        $requested = trim($requested);
        if ($requested === '') {
            $requested = 'file';
        }

        $ext = pathinfo($requested, PATHINFO_EXTENSION);
        $base = pathinfo($requested, PATHINFO_FILENAME);
        if ($base === '') {
            $base = $requested;
            $ext = '';
        }

        $taken = [];
        foreach ($takenNames as $name) {
            $trimmed = trim($name);
            if ($trimmed === '') {
                continue;
            }
            $key = $ignoreExtension
                ? mb_strtolower(pathinfo($trimmed, PATHINFO_FILENAME))
                : mb_strtolower($trimmed);
            if ($key !== '') {
                $taken[$key] = true;
            }
        }

        return self::deduplicate($base, $ext, $taken, $ignoreExtension, $maxLength);
    }

    /**
     * Подбирает свободное имя папки («Папка (1)», «v1.0 (1)»), не воспринимая точку как расширение.
     *
     * @param iterable<string> $takenNames
     */
    public static function resolveFolderName(
        string $requested,
        iterable $takenNames,
        int $maxLength = self::MAX_LENGTH,
    ): string {
        $requested = trim($requested);
        if ($requested === '') {
            $requested = 'Папка';
        }

        $taken = [];
        foreach ($takenNames as $name) {
            $trimmed = trim($name);
            if ($trimmed !== '') {
                $taken[mb_strtolower($trimmed)] = true;
            }
        }

        return self::deduplicate($requested, '', $taken, false, $maxLength);
    }

    /**
     * @param array<string, true> $taken
     */
    private static function deduplicate(
        string $base,
        string $ext,
        array $taken,
        bool $keyWithoutExt,
        int $maxLength,
    ): string {
        $suffixDot = $ext !== '' ? '.' . $ext : '';
        $initialFull = $base . $suffixDot;
        $initialKey = $keyWithoutExt ? mb_strtolower($base) : mb_strtolower($initialFull);

        if (!isset($taken[$initialKey])) {
            return $initialFull;
        }

        $root = preg_replace('/\s+\(\d+\)$/u', '', $base);
        if (!is_string($root) || $root === '') {
            $root = $base;
        }

        for ($i = 1; ; $i++) {
            $counter = sprintf(' (%d)', $i);
            $maxRoot = max(1, $maxLength - mb_strlen($counter) - mb_strlen($suffixDot));
            $candidateBase = mb_substr($root, 0, $maxRoot) . $counter;
            $candidateFull = $candidateBase . $suffixDot;
            $candidateKey = $keyWithoutExt ? mb_strtolower($candidateBase) : mb_strtolower($candidateFull);
            if (!isset($taken[$candidateKey])) {
                return $candidateFull;
            }
        }
    }
}
