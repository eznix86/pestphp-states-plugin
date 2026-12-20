<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ChargeOrder implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public readonly int $orderId, public readonly bool $guarded = false) {}

    public function handle(PaymentGateway $gateway): void
    {
        $order = Order::query()->findOrFail($this->orderId);

        if ($this->guarded && $order->status !== 'pending') {
            return;
        }

        $order->payments()->create(['amount' => 100]);
        $paid = $gateway->charge(100, 'order-'.$order->id) === 'ok';
        $order->update(['status' => $paid ? 'paid' : 'declined']);

        if ($paid) {
            SendReceipt::dispatch($order);
        }
    }
}
