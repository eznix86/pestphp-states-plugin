<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

class Biller
{
    private int $charged = 0;

    private string $result = 'none';

    public function __construct(private readonly PaymentGateway $gateway, private readonly Tally $tally) {}

    public function bill(): void
    {
        $this->tally->hit();
        $this->charged = (int) round(100 * $this->fetchRate());
        $this->result = $this->gateway->charge($this->charged, 'bill');
    }

    public function charged(): int
    {
        return $this->charged;
    }

    public function result(): string
    {
        return $this->result;
    }

    protected function fetchRate(): float
    {
        return 1.0;
    }
}
