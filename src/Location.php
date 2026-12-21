<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Location
{
    /**
     * @return array{file: string, line: int}
     */
    public static function callerFrame(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file !== null && ! self::isInternal($file)) {
                return ['file' => $file, 'line' => $frame['line'] ?? 0];
            }
        }

        return ['file' => '', 'line' => 0];
    }

    private static function isInternal(string $file): bool
    {
        return str_starts_with($file, __DIR__.DIRECTORY_SEPARATOR) || str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR);
    }
}
