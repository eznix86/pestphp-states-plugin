<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Vending;

interface Dispenser
{
    public function dispense(string $item): string;
}
