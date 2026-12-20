<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Support\SharedStats;

final class Stats
{
    /**
     * @var list<array{name: string, states: int, steps: int, seconds: float, complete: bool, paths: int, seed: int|null, notes: list<string>}>
     */
    private static array $entries = [];

    /**
     * @param  list<string>  $notes
     */
    public static function record(string $name, int $states, int $steps, float $seconds, bool $complete, int $paths, ?int $seed = null, array $notes = []): void
    {
        $entry = ['name' => $name, 'states' => $states, 'steps' => $steps, 'seconds' => $seconds, 'complete' => $complete, 'paths' => $paths, 'seed' => $seed, 'notes' => $notes];
        self::$entries[] = $entry;

        if (SharedStats::shared()) {
            SharedStats::write($entry);
        }
    }

    /**
     * @return list<array{name: string, states: int, steps: int, seconds: float, complete: bool, paths: int, seed: int|null, notes: list<string>}>
     */
    public static function all(): array
    {
        return self::$entries;
    }

    public static function line(int $states, int $steps, float $seconds, bool $complete, ?int $seed = null): string
    {
        if ($seed !== null) {
            return sprintf('%d walks · %d steps (random, seed %d) · %.2fs', $states, $steps, $seed, $seconds);
        }

        return $complete
            ? sprintf('%d states · complete · %.2fs', $states, $seconds)
            : sprintf('%d states · %d steps (bounded) · %.2fs', $states, $steps, $seconds);
    }

    public static function reset(): void
    {
        self::$entries = [];
    }
}
