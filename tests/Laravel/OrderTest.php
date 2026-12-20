<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Eznix86\PestStates\Tests\Support;
use Illuminate\Support\Facades\DB;

function doubleChargeOnOrders(): Closure
{
    return fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1);
}

it('finds the double charge through the container and shows the rows that changed', function () {
    $message = explorationFailure(doubleChargeOnOrders());

    expect($message)
        ->toContain('new Order')
        ->toContain("1  pay(100)    PaymentGateway::charge → TimeoutException  status: 'unknown', payments: 1")
        ->toContain("2  retry(100)  PaymentGateway::charge → 'ok'              status: 'paid', payments: 2")
        ->toContain('tests/Fixtures/Laravel/Order.php:')
        ->toContain('Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded.');
});

it('passes when a call is allowed only once', function () {
    expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1);
});

it('leaves no fake in the container and no row or open transaction behind', function () {
    $level = DB::transactionLevel();
    expect(app()->bound(PaymentGateway::class))->toBeFalse();

    explorationFailure(doubleChargeOnOrders());

    expect(app()->bound(PaymentGateway::class))->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(Order::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0);
});

it('resolves a class subject from the container with the fake injected', function () {
    $message = explorationFailure(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $checkout) => $checkout->chargeCount() > 1));

    expect($message)->toContain('PaymentGateway::charge → TimeoutException')->toContain('toNever broken, after 2 steps');
});

it('gives rules a model refreshed from the database', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->canReceive('tamper')
        ->toNever(fn (Order $order) => $order->status === 'tampered'));

    expect($message)->toContain('1  tamper()')->toContain("status: 'tampered'");
});

it('gives a rule with two parameters the model as it was before the step', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->canReceive('cancel')
        ->toNever(fn (Order $before, Order $after) => $before->status === 'pending' && $after->status === 'cancelled'));

    expect($message)->toContain('1  cancel()')->toContain("status: 'cancelled'");
});

it('skips a state that was seen, and ignoring() makes columns not count as state', function () {
    $explore = fn (string ...$ignored) => fn () => expect(Order::factory()->pending())
        ->canReceive('note')->with(['a', 'b', 'c'])
        ->maxSteps(3)
        ->ignoring(...$ignored)
        ->toNever(fn (Order $order) => $order->status === 'tampered');

    $explore()();
    $explore('note')();

    [$withNote, $ignoringNote] = array_slice(Stats::all(), -2);

    expect($withNote['states'])->toBe(4)->and($ignoringNote['states'])->toBe(1);
});

it('writes a replay that fails on the double charge', function () {
    Settings::$writeReplays = true;
    explorationFailure(doubleChargeOnOrders());
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))
        ->toContain('replay(Order::factory()->pending())')
        ->toContain('->watching(\Eznix86\PestStates\Tests\Fixtures\Laravel\Payment::class)');

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNever broken, after 2 steps');
});
