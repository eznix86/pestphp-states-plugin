<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

use Closure;

final class Holder
{
    public Counter $counter;

    public Closure $callback;

    public function __construct()
    {
        $this->counter = new Counter;
        $this->callback = fn (): int => 1;
    }

    public function bump(): void
    {
        $this->counter->increment();
    }
}
