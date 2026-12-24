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
            return sprintf('%s · %s (random, seed %d) · %.2fs', self::count($states, 'walk'), self::count($steps, 'step'), $seed, $seconds);
        }

        return $complete
            ? sprintf('%s · complete · %.2fs', self::count($states, 'state'), $seconds)
            : sprintf('%s · %s (bounded) · %.2fs', self::count($states, 'state'), self::count($steps, 'step'), $seconds);
    }

    public static function count(int $count, string $noun): string
    {
        return sprintf('%d %s%s', $count, $noun, $count === 1 ? '' : 's');
    }
}
