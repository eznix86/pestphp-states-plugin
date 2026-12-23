<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Settings
{
    public const int DEFAULT_MAX_STEPS = 6;

    public const int DEFAULT_MAX_STATES = 100000;

    public const int DEFAULT_WALKS = 1000;

    public static ?int $stepsOverride = null;

    public static bool $random = false;

    public static ?int $seed = null;

    public static int $walks = self::DEFAULT_WALKS;

    private static ?Folders $folders = null;

    /**
     * @var list<array{string, int, int, bool}>
     */
    private static array $registered = [];

    public static function register(string $directory, int $maxSteps, int $maxStates, bool $strict): void
    {
        self::$registered[] = [$directory, $maxSteps, $maxStates, $strict];
    }

    public static function folders(): Folders
    {
        if (! self::$folders instanceof Folders) {
            self::$folders = new Folders;

            foreach (self::$registered as [$directory, $maxSteps, $maxStates, $strict]) {
                self::$folders->add($directory, $maxSteps, $maxStates);

                if ($strict) {
                    self::$folders->markStrict($directory);
                }
            }
        }

        return self::$folders;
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
        self::$random = false;
        self::$seed = null;
        self::$walks = self::DEFAULT_WALKS;
    }
}
