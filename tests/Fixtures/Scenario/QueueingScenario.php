<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\SendReceipt;

final class QueueingScenario implements Scenario
{
    public function start(): void
    {
        Order::query()->create(['id' => 1, 'status' => 'pending']);
    }

    public function notify(): void
    {
        SendReceipt::dispatch(Order::query()->findOrFail(1));
    }
}
