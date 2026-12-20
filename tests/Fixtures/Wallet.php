<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Wallet
{
    public function __construct(private int $balance = 0, private readonly bool $guarded = false) {}

    public function deposit(int $amount): void
    {
        $this->balance += $amount;
    }

    public function withdraw(int $amount): void
    {
        if ($this->guarded && $amount > $this->balance) {
            throw new InsufficientFunds;
        }

        $this->balance -= $amount;
    }

    public function balance(): int
    {
        return $this->balance;
    }
}
