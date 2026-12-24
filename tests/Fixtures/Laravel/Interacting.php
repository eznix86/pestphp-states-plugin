<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\ManuallyFailedException;
use Illuminate\Queue\MaxAttemptsExceededException;
use RuntimeException;
use Throwable;

final class Interacting implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $orderId, public readonly string $action) {}

    public function handle(): void
    {
        $order = Order::query()->findOrFail($this->orderId);
        $order->update(['note' => $order->note.$this->attempts()]);

        match ($this->action) {
            'release' => $this->release(10),
            'fail' => $this->fail(new RuntimeException('boom')),
            'failWithText' => $this->fail('stop'),
            default => $this->delete(),
        };
    }

    public function failed(Throwable $e): void
    {
        $order = Order::query()->findOrFail($this->orderId);
        $order->update(['note' => $order->note.'!'.match (true) {
            $e instanceof MaxAttemptsExceededException => 'max',
            $e instanceof ManuallyFailedException => 'text',
            default => 'exception',
        }]);
    }
}
