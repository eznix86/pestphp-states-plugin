<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

class Invoice
{
    private int $total = 0;

    public function finalize(): void
    {
        $this->total = (int) round(100 * $this->fetchRate());
    }

    public function total(): int
    {
        return $this->total;
    }

    protected function fetchRate(): float
    {
        return 1.0;
    }
}
