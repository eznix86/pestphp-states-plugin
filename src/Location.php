<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Location
{
    public static function testFile(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || self::isInternal($file)) {
                continue;
            }

            return $file;
        }

        return '';
    }

    public static function testLine(): int
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file !== null && ! self::isInternal($file)) {
                return $frame['line'] ?? 0;
            }
        }

        return 0;
    }

    public static function isInternal(string $file): bool
    {
        return str_starts_with($file, __DIR__.DIRECTORY_SEPARATOR) || str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR);
    }
}
