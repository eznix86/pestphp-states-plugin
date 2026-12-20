<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Support;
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

it('writes a replay with the job in it that fails on the bug and passes on the fix', function () {
    Settings::$writeReplays = true;
    explorationFailure(cancelledOrderCharged(guarded: false));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))
        ->toContain('->withQueue()')
        ->toContain("->call('checkout', false)")
        ->toContain('->runJob(\Eznix86\PestStates\Tests\Fixtures\Laravel\ChargeOrder::class)');

    [$red, $output] = Support::pest([$file]);

    expect($red)->toBeGreaterThan(0)->and($output)->toContain('toNever broken, after 3 steps')->and($output)->toContain('3  job ChargeOrder');

    file_put_contents($file, str_replace("->call('checkout', false)", "->call('checkout', true)", (string) file_get_contents($file)));

    [$green] = Support::pest([$file]);

    expect($green)->toBe(0);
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
