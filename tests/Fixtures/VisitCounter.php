<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class VisitCounter
{
    public int $count = 0;

    public function visit(): void
    {
        $this->count++;
    }

    public function reset(): void
    {
        $this->count = 0;
    }
}
