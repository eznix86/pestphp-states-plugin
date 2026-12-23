<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Desk;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Illuminate\Support\Facades\DB;

function chargeAgainstCancel(bool $locked, bool $real = false): Closure
{
    return function () use ($locked, $real) {
        $chain = expect(Order::factory()->pending())
            ->canReceive('chargeNow')->with([$locked])->concurrently(with: 'cancelNow')
            ->canReceive('cancelNow')->with([$locked])
            ->mayThrow(NotAllowed::class);

        return ($real ? $chain->onConnection('testing') : $chain)
            ->toNever(fn (Order $order) => $order->status === 'cancelled' && $order->note === 'paid');
    };
}

it('finds a charge that overwrites a cancel and shows which request ran which call', function () {
    $message = explorationFailure(chargeAgainstCancel(locked: false));

    expect($message)
        ->toContain('toNever broken, after 1 step')
        ->toContain('1  #1 chargeNow(false) and #2 cancelNow(false), running at the same time')
        ->toContain("status: 'cancelled'")
        ->toContain("note: 'paid'");

    expect(queryTrace($message))->toContain('#1  update orders set note = \'paid\' where orders.id = 1')
        ->toContain('#2  update orders set status = \'cancelled\' where orders.id = 1');
});

it('passes when both calls take the row lock first', function () {
    chargeAgainstCancel(locked: true)();
});

it('runs a call of a plain class against another call of the same class', function () {
    $message = explorationFailure(fn () => expect(Desk::class)
        ->canReceive('charge')->concurrently(with: 'cancel')
        ->canReceive('cancel')
        ->watching(Order::class, Payment::class)
        ->toNever(fn () => DB::table('orders')->where('status', 'cancelled')->exists() && DB::table('payments')->exists()));

    expect($message)
        ->toContain('1  #1 charge() and #2 cancel(), running at the same time')
        ->toContain('#1  select exists');
});

it('finds the same race on the real database', function () {
    onRealDatabase();

    expect(explorationFailure(chargeAgainstCancel(locked: false, real: true)))
        ->toContain('#1 chargeNow(false) and #2 cancelNow(false), running at the same time');
});

it('passes on the real database when both calls lock the row', function () {
    onRealDatabase();

    chargeAgainstCancel(locked: true, real: true)();
});

it('refuses a with: name that has no canReceive() in the chain', function () {
    expect(fn () => expect(Order::factory()->pending())
        ->canReceive('chargeNow')->concurrently(with: 'cancelNow')
        ->toNever(fn () => false))
        ->toThrow(LogicException::class, "concurrently(with: 'cancelNow') needs canReceive('cancelNow') in the same chain.");
});
