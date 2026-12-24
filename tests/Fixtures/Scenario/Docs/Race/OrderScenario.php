<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Race;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;

final class OrderScenario implements Scenario
{
    public function start(): void
    {
        Order::query()->create(['id' => 1, 'status' => 'pending']);
    }

    public function charge(): void
    {
        Order::findOrFail(1)->chargeNow();
    }

    public function cancel(): void
    {
        Order::findOrFail(1)->cancelNow();
    }
}
