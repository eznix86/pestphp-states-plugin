<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

interface PaymentGateway
{
    public function charge(int $amount, string $key): string;
}
