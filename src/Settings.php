<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Settings
{
    public const int DEFAULT_MAX_STEPS = 6;

    public const int DEFAULT_MAX_STATES = 100000;

    public const float MEMORY_SHARE = 0.8;

    public static ?int $memoryLimit = null;

    public static ?int $stepsOverride = null;

    public static bool $writeReplays = true;

    public static ?string $replayFolder = null;

    /**
     * @var array<string, int>
     */
    private static array $folders = [];

    /**
     * @var array<string, int>
     */
    private static array $stateFolders = [];

    public static function folder(string $directory, int $maxSteps, ?int $maxStates = null): void
    {
        self::$folders[rtrim($directory, DIRECTORY_SEPARATOR)] = $maxSteps;

        if ($maxStates !== null) {
            self::$stateFolders[rtrim($directory, DIRECTORY_SEPARATOR)] = $maxStates;
        }
    }

    public static function maxStates(string $testFile, ?int $explicit): int
    {
        if ($explicit !== null) {
            return $explicit;
        }

        $best = self::deepest(self::$stateFolders, $testFile);

        return $best === null ? self::DEFAULT_MAX_STATES : self::$stateFolders[$best];
    }

    public static function memoryCeiling(): ?int
    {
        $limit = self::$memoryLimit ?? self::iniBytes(ini_get('memory_limit'));

        return $limit === null ? null : (int) ($limit * self::MEMORY_SHARE);
    }

    public static function maxSteps(string $testFile, ?int $explicit): int
    {
        if (self::$stepsOverride !== null) {
            return self::$stepsOverride;
        }

        if ($explicit !== null) {
            return $explicit;
        }

        $best = self::deepest(self::$folders, $testFile);

        return $best === null ? self::DEFAULT_MAX_STEPS : self::$folders[$best];
    }

    public static function replayFolder(): ?string
    {
        if (self::$replayFolder !== null) {
            return self::$replayFolder;
        }

        $environment = getenv('PEST_STATES_REPLAYS');

        return is_string($environment) && $environment !== '' ? rtrim($environment, DIRECTORY_SEPARATOR) : null;
    }

    public static function reset(): void
    {
        self::$stepsOverride = null;
        self::$writeReplays = true;
        self::$replayFolder = null;
        self::$folders = [];
        self::$stateFolders = [];
        self::$memoryLimit = null;
    }

    /**
     * @param  array<string, int>  $folders
     */
    private static function deepest(array $folders, string $testFile): ?string
    {
        $best = null;

        foreach (array_keys($folders) as $directory) {
            if (str_starts_with($testFile, $directory.DIRECTORY_SEPARATOR) && ($best === null || strlen($directory) > strlen($best))) {
                $best = $directory;
            }
        }

        return $best;
    }

    private static function iniBytes(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || (int) $value <= 0) {
            return null;
        }

        $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];

        return (int) $value * ($units[strtolower(substr($value, -1))] ?? 1);
    }
}
