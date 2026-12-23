<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Folders
{
    /**
     * @var array<string, int>
     */
    private array $steps = [];

    /**
     * @var array<string, int>
     */
    private array $states = [];

    /**
     * @var array<string, true>
     */
    private array $strict = [];

    public function add(string $directory, int $maxSteps, ?int $maxStates = null): void
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        $this->steps[$directory] = $maxSteps;

        if ($maxStates !== null) {
            $this->states[$directory] = $maxStates;
        }
    }

    public function markStrict(string $directory): void
    {
        $this->strict[rtrim($directory, DIRECTORY_SEPARATOR)] = true; // @pest-mutate-ignore: TrueToFalse
    }

    public function strict(string $testFile, ?bool $explicit): bool
    {
        return $explicit ?? array_any(array_keys($this->strict), fn (string $directory): bool => self::contains($directory, $testFile));
    }

    public function maxStates(string $testFile, ?int $explicit): int
    {
        return $explicit ?? $this->deepest($this->states, $testFile) ?? Settings::DEFAULT_MAX_STATES;
    }

    public function maxSteps(string $testFile, ?int $explicit): int
    {
        return $explicit ?? $this->deepest($this->steps, $testFile) ?? Settings::DEFAULT_MAX_STEPS;
    }

    /**
     * @param  array<string, int>  $limits
     */
    private function deepest(array $limits, string $testFile): ?int
    {
        $best = null;

        foreach (array_keys($limits) as $directory) {
            if (self::contains($directory, $testFile) && ($best === null || strlen($directory) > strlen($best))) { // @pest-mutate-ignore: GreaterToGreaterOrEqual
                $best = $directory;
            }
        }

        return $best === null ? null : $limits[$best];
    }

    private static function contains(string $directory, string $testFile): bool
    {
        return str_starts_with($testFile, $directory.DIRECTORY_SEPARATOR);
    }
}
