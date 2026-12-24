<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ReleasingCharge implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $orderId, public readonly bool $recheck = false) {}

    public function handle(PaymentGateway $gateway): void
    {
        $order = Order::query()->findOrFail($this->orderId);

        if (($this->recheck || $this->attempts() === 1) && $order->status !== 'pending') {
            return;
        }

        try {
            $gateway->charge(100, 'order-'.$this->orderId);
        } catch (TimeoutException) {
            $this->release(30);

            return;
        }

        $order->update(['note' => $order->status === 'cancelled' ? 'charged after cancel' : 'charged']);
    }
}
