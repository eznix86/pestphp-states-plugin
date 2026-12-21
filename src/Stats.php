<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Support\Entry;
use Eznix86\PestStates\Support\SharedStats;

final class Stats
{
    /**
     * @var list<Entry>
     */
    private static array $entries = [];

    public static function record(Entry $entry): void
    {
        self::$entries[] = $entry;

        if (SharedStats::shared()) {
            SharedStats::write($entry);
        }
    }

    /**
     * @return list<Entry>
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
}
