<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

final class WriterScenario implements Scenario
{
    public function start(): void
    {
        Order::query()->create(['id' => 1, 'status' => 'pending']);
    }

    public function rename(PaymentGateway $gateway): void
    {
        $gateway->charge(1, 'rename');
        Order::query()->whereKey(1)->update(['status' => 'paid']);
        $gateway->charge(2, 'rename');
    }

    public function chargeOnly(PaymentGateway $gateway): void
    {
        $gateway->charge(1, 'only');
    }

    public function idle(): void {}
}
