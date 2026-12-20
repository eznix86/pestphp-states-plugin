<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Splitter
{
    private int $share = 0;

    public function split(int $parts): void
    {
        $this->share = intdiv(100, $parts);
    }
}
