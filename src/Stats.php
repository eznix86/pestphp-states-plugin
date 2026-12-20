<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Support\SharedStats;

final class Stats
{
    /**
     * @var list<array{name: string, states: int, steps: int, seconds: float}>
     */
    private static array $entries = [];

    public static function record(string $name, int $states, int $steps, float $seconds): void
    {
        $entry = ['name' => $name, 'states' => $states, 'steps' => $steps, 'seconds' => $seconds];
        self::$entries[] = $entry;

        if (SharedStats::shared()) {
            SharedStats::write($entry);
        }
    }

    /**
     * @return list<array{name: string, states: int, steps: int, seconds: float}>
     */
    public static function all(): array
    {
        return self::$entries;
    }

    public static function line(int $states, int $steps, float $seconds): string
    {
        return sprintf('%d states · %d steps · %.2fs', $states, $steps, $seconds);
    }

    public static function reset(): void
    {
        self::$entries = [];
    }
}
