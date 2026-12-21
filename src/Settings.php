<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Settings
{
    public const int DEFAULT_MAX_STEPS = 6;

    public const int DEFAULT_MAX_STATES = 100000;

    public const int DEFAULT_WALKS = 1000;

    public static ?int $stepsOverride = null;

    public static bool $writeReplays = true;

    public static bool $random = false;

    public static ?int $seed = null;

    public static int $walks = self::DEFAULT_WALKS;

    private static ?Folders $folders = null;

    public static function folders(): Folders
    {
        return self::$folders ??= new Folders;
    }

    public static function maxSteps(string $testFile, ?int $explicit): int
    {
        return self::$stepsOverride ?? self::folders()->maxSteps($testFile, $explicit);
    }

    public static function walks(): ?Walks
    {
        if (! self::$random) {
            return null;
        }

        self::$seed ??= random_int(0, 4294967295);

        return new Walks(self::$walks, self::$seed);
    }

    public static function reset(): void
    {
        self::$stepsOverride = null;
        self::$writeReplays = true;
        self::$random = false;
        self::$seed = null;
        self::$walks = self::DEFAULT_WALKS;
    }
}
