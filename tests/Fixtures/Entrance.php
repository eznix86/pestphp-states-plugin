<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Entrance
{
    public static int $entered = 0;

    /**
     * @var list<int>
     */
    public static array $log = [];

    public function enter(int $times): void
    {
        self::$entered += $times;
        self::$log[] = $times;
    }
}
