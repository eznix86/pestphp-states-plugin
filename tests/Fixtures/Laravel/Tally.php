<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

final class Tally
{
    private int $count = 0;

    public function hit(): void
    {
        $this->count++;
    }

    public function count(): int
    {
        return $this->count;
    }
}
