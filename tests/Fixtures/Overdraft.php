<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Overdraft
{
    public function __construct(public int $balance = 10) {}

    public function withdraw(int $amount): void
    {
        $this->balance -= $amount;

        if ($this->balance < 0) {
            throw new Overdrawn;
        }
    }

    public function deposit(int $amount): void
    {
        $this->balance += $amount;
    }
}
