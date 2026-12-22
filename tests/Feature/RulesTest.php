<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Overdraft;
use Eznix86\PestStates\Tests\Fixtures\Overdrawn;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Shipment;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

it('fails toNeverStall in a state where every call is refused', function () {
    $message = explorationFailure(fn () => expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall());

    expect($message)
        ->toContain('toNeverStall: stuck, after 1 step')
        ->toContain('1  push()')
        ->toContain('In this state coin() and push() all throw. The subject cannot move forward.');
});

it('passes toNeverStall when some call is always allowed', function () {
    expect(Gate::class)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall();
});

it('does not call a state stuck when the unless closure says it is terminal', function () {
    expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (Gate $gate) => $gate->isJammed());
});

it('still fails toNeverStall in a stuck state the unless closure does not cover', function () {
    $message = explorationFailure(fn () => expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (Gate $gate) => ! $gate->isJammed()));

    expect($message)->toContain('toNeverStall: stuck');
});

it('does not call a state stuck when a call is only refused under some fake outcomes', function () {
    expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', new TimeoutException))
        ->canReceive('pay')->with([100])->atMost()->once()
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(1)
        ->toNeverStall();
});

it('checks toEndUp where a path ends stuck', function () {
    $exploration = fn (bool $cancellable) => fn () => expect(Checkout::class)
        ->with(cancellableAfterDecline: $cancellable)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->once()
        ->canReceive('cancel')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toEndUp(fn (Checkout $c) => $c->isSettled());

    expect(explorationFailure($exploration(false)))
        ->toContain('toEndUp not true at the end of a path, after 1 step')
        ->toContain("status: 'declined'")
        ->toContain('At the end of this path, toEndUp(fn (Checkout $c) => $c->isSettled()) is false.');
    expect(explorationFailure($exploration(true)))->toBe('');
});

it('checks a whenever rule only on paths where the condition held', function () {
    $exploration = fn (int $steps) => fn () => expect(Shipment::class)
        ->canReceive('pack')->once()
        ->canReceive('ship')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->maxSteps($steps)
        ->whenever(fn (Shipment $s) => $s->isPacked())->toEndUp(fn (Shipment $s) => $s->isShipped());

    expect(explorationFailure($exploration(1)))
        ->toContain('toEndUp not true at the end of a path, after 1 step')
        ->toContain('1  pack()');
    expect(explorationFailure($exploration(3)))->toBe('');
});

it('does not require the end state on paths where the condition never held', function () {
    expect(Shipment::class)
        ->canReceive('ship')
        ->mayThrow(NotAllowed::class)
        ->whenever(fn (Shipment $s) => $s->isPacked())->toEndUp(fn (Shipment $s) => $s->isShipped());
});

it('reports a bug that the explorer was told to expect when the rest of the chain also holds', function () {
    expect(Shipment::class)
        ->canReceive('pack')
        ->canReceive('ship')
        ->mayThrow(NotAllowed::class)
        ->not->toNever(fn (Shipment $s) => $s->isShipped())
        ->toNever(fn (Shipment $s) => ! $s->isPacked() && $s->isShipped());
});

it('checks the state a refused call leaves behind', function () {
    $message = explorationFailure(fn () => expect(Overdraft::class)
        ->canReceive('withdraw')->with([15])
        ->mayThrow(Overdrawn::class)
        ->toNever(fn (Overdraft $a) => $a->balance < 0));

    expect($message)->toContain('toNever broken, after 1 step')->toContain('1  withdraw(15)');
});

it('goes on from the state a refused call leaves behind', function () {
    $message = explorationFailure(fn () => expect(Overdraft::class)
        ->canReceive('withdraw')->with([15])
        ->canReceive('deposit')->with([20])
        ->mayThrow(Overdrawn::class)
        ->toNever(fn (Overdraft $a) => $a->balance === 15));

    expect($message)->toContain('after 2 steps')->toContain('1  withdraw(15)')->toContain('2  deposit(20)');
});
