<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Pay;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;

final class OrderScenario implements Scenario
{
    public function start(): void
    {
        Order::factory()->create(['id' => 1]);
    }

    public function pay(PayOrder $action, int $amount): void
    {
        $action->handle(Order::findOrFail(1), $amount);
    }

    public function retry(PayOrder $action, int $amount): void
    {
        $action->handle(Order::findOrFail(1), $amount);
    }

    public function cancel(CancelOrder $action): void
    {
        $action->handle(Order::findOrFail(1));
    }
}
