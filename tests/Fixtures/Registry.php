<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Registry
{
    public static int $count = 0;

    /**
     * @var list<string>
     */
    public static array $entries = [];
}
