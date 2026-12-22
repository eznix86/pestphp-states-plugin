<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Support\Facades\Queue;

function cancelledOrderCharged(bool $guarded): Closure
{
    return fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('checkout')->with([$guarded])->once()
        ->canReceive('cancel')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Order $before, Order $after) => $before->status === 'cancelled' && $after->status !== 'cancelled');
}

it('finds a bug that only shows when the queued job runs after another call', function () {
    $message = explorationFailure(cancelledOrderCharged(guarded: false));

    expect($message)
        ->toContain('toNever broken, after 3 steps')
        ->toMatch('/1  checkout\(false\)\s+queue: \[ChargeOrder\]/')
        ->toContain('2  cancel()')
        ->toContain("status: 'cancelled'")
        ->toContain('3  job ChargeOrder')
        ->toContain("PaymentGateway::charge → 'ok'");
});

it('passes when the job checks the order before it charges', function () {
    cancelledOrderCharged(guarded: true)();
});

it('runs the job with the dependencies of handle() from the container', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('declined'))
        ->canReceive('checkout')->once()
        ->toNever(fn (Order $order) => $order->status === 'declined'));

    expect($message)->toContain('2  job ChargeOrder')->toContain("PaymentGateway::charge → 'declined'");
});

it('offers the jobs that a job dispatches', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('checkout')->once()
        ->toNever(fn (Order $order) => $order->note === 'receipt sent'));

    expect($message)
        ->toContain('toNever broken, after 3 steps')
        ->toContain('2  job ChargeOrder')
        ->toContain('queue: [SendReceipt]')
        ->toContain('3  job SendReceipt');
});

it('keeps the pending jobs in the state, so a state with a job waiting is not skipped', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('checkout')->once()
        ->canReceive('cancel')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Order $order) => $order->payments()->count() > 0 && $order->status === 'pending'));

    expect($message)->toBe('');
});

it('puts the real queue back after the exploration', function () {
    $queue = app('queue');

    cancelledOrderCharged(guarded: true)();

    expect(app('queue'))->toBe($queue)->and(Queue::getFacadeRoot())->toBe($queue);
});

it('does not call a state stuck while a queued job can still run', function () {
    expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('checkout')->once()
        ->canReceive('cancel')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (Order $order) => $order->note === 'receipt sent' || $order->status === 'cancelled');
});
