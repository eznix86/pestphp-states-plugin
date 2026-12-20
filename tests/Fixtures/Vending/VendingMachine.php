<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Vending;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class VendingMachine
{
    private const int PRICE = 2;

    private int $moneyIn = 0;

    private int $balance = 0;

    private int $sales = 0;

    private int $refunds = 0;

    public function __construct(
        private readonly Dispenser $dispenser,
        private readonly bool $keepsBalanceAfterJam = false,
    ) {}

    public function insert(int $coin): void
    {
        $this->moneyIn += $coin;
        $this->balance += $coin;
    }

    public function select(string $item): void
    {

        if ($this->balance < self::PRICE) {
            throw new NotAllowed;
        }

        if ($this->dispenser->dispense($item) === 'ok') {
            $this->sales += self::PRICE;
            $this->balance -= self::PRICE;

            return;
        }

        $this->refunds += self::PRICE;
        $this->balance -= $this->keepsBalanceAfterJam ? 0 : self::PRICE;
    }

    public function refund(): void
    {

        if ($this->balance === 0) {
            throw new NotAllowed;
        }

        $this->refunds += $this->balance;
        $this->balance = 0;
    }

    public function moneyIn(): int
    {
        return $this->moneyIn;
    }

    public function paidOut(): int
    {
        return $this->sales + $this->refunds;
    }

    public function isBalanced(): bool
    {
        return $this->moneyIn === $this->sales + $this->refunds + $this->balance;
    }
}
