<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Subscription;

interface BillingGateway
{
    public function charge(int $cents): string;
}
