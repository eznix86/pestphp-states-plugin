<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class FlakyCharge implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $orderId) {}

    public function handle(PaymentGateway $gateway): void
    {
        $gateway->charge(100, 'order-'.$this->orderId);
        Order::query()->findOrFail($this->orderId)->update(['status' => 'paid']);
    }

    public function failed(): void
    {
        Order::query()->findOrFail($this->orderId)->update(['status' => 'failed']);
    }
}
