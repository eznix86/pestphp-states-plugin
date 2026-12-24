<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Pay;

use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class CancelOrder
{
    public function handle(Order $order): void
    {
        if (! in_array($order->status, ['pending', 'unknown'], true)) {
            throw new NotAllowed;
        }

        $order->update(['status' => 'cancelled']);
    }
}
