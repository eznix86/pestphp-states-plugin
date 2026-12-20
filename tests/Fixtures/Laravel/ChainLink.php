<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ChainLink implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $orderId, public readonly string $label, public readonly bool $fails = false) {}

    public function handle(): void
    {
        if ($this->fails) {
            throw new TimeoutException;
        }

        $order = Order::query()->findOrFail($this->orderId);
        $order->update(['note' => $order->note.$this->label]);
    }

    public function failed(): void {}
}
