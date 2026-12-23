<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

final class PlayLog
{
    public static function built(?int $set = null): int
    {
        static $built = 0;

        return $built = $set ?? $built;
    }

    public static function record(): void
    {
        self::built(self::built() + 1);
    }
}
