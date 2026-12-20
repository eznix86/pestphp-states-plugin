<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class CappedWallet
{
    private int $balance = 0;

    public function __construct(private readonly int $cap = 10) {}

    public function deposit(int $amount): void
    {
        if ($this->balance + $amount > $this->cap) {
            throw new NotAllowed;
        }

        $this->balance += $amount;
    }

    public function withdraw(int $amount): void
    {
        if ($amount > $this->balance) {
            throw new NotAllowed;
        }

        $this->balance -= $amount;
    }

    public function balance(): int
    {
        return $this->balance;
    }
}
