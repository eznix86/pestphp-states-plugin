<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Scenario\PaymentScenario;

function payingScenario(): mixed
{
    return expect(PaymentScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'));
}

it('finds a double payment with a State rule and names the call that caused it', function () {
    $message = explorationFailure(fn () => payingScenario()
        ->canReceive('pay')->with([100])->twice()
        ->watching(Payment::class)
        ->toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1));

    expect($message)->toContain('toNever broken, after 2 steps')->toContain('pay(100)');
});

it('has the rows start() wrote on every path without watching() them', function () {
    expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->row(Order::class, 1) === null);
});

it('does not run start() again for racing requests', function () {
    $message = explorationFailure(fn () => payingScenario()
        ->canReceive('pay')->with([100])->concurrently(2)
        ->watching(Payment::class)
        ->toNever(fn (State $state) => $state->rows(Order::class)->count() !== 1));

    expect($message)->toBe('');
});

it('hands State to untyped rules of a scenario', function () {
    expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn ($state) => ! $state instanceof State);
});

it('checks State rules and subject-typed rules in one chain', function () {
    expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->row(Order::class, 1)?->status === 'paid')
        ->toNever(fn (PaymentScenario $scenario) => $scenario instanceof stdClass);
});

it('gives onEveryStep the State before and after the step', function () {
    $message = explorationFailure(fn () => payingScenario()
        ->canReceive('pay')->with([100])->once()
        ->canReceive('cancel')->once()
        ->onEveryStep(fn (State $before, State $after) => $before->row(Order::class, 1)->status !== 'paid' || $after->row(Order::class, 1)->status === 'paid'));

    expect($message)->toContain('onEveryStep broken')->toContain('cancel()');
});

it('throws when a rule reads a model whose table is not watched', function () {
    expect(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->rows(Payment::class)->isNotEmpty()))
        ->toThrow(LogicException::class, 'watching('.Payment::class.'::class)');
});

it('throws when a rule lazy loads a relation of a State row', function () {
    expect(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->row(Order::class, 1)->payments->isNotEmpty()))
        ->toThrow(LogicException::class, 'cannot lazy load [payments]');
});

it('fills the last parameters with with() and injects the leading services', function () {
    payingScenario()
        ->canReceive('pay')->with([100, 250])->once()
        ->watching(Payment::class)
        ->toNever(fn (State $state) => ! in_array($state->rows(Payment::class)->sum('amount'), [0, 100, 250], true));
    expect(true)->toBeTrue();
});

it('refuses with() before canReceive() on a scenario', function () {
    expect(fn () => payingScenario()->with(1))->toThrow(LogicException::class, 'start() takes no arguments');
});

it('refuses start as a call on a scenario', function () {
    expect(fn () => payingScenario()->canReceive('start'))->toThrow(LogicException::class, 'start() is the Init');
});

it('passes toNeverStall when the State unless closure returns a truthy value', function () {
    expect(PaymentScenario::class)
        ->canReceive('settle')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (State $state) => $state->rows(Order::class)->count());
});

it('fails toNeverStall when the State unless closure returns a falsy value', function () {
    $message = explorationFailure(fn () => expect(PaymentScenario::class)
        ->canReceive('settle')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (State $state) => $state->rows(Order::class)->count() - 1));

    expect($message)->toContain('toNeverStall: stuck');
});

it('checks toEndUp with State once the whenever State condition held', function () {
    $message = explorationFailure(fn () => payingScenario()
        ->canReceive('pay')->with([100])->once()
        ->watching(Payment::class)
        ->whenever(fn (State $state) => $state->row(Order::class, 1)->status === 'paid')
        ->toEndUp(fn (State $state) => $state->rows(Payment::class)->count() === 2));

    expect($message)->toContain('toEndUp');
});

it('passes toEndUp with State when the condition holds at the end', function () {
    payingScenario()
        ->canReceive('pay')->with([100])->once()
        ->watching(Payment::class)
        ->whenever(fn (State $state) => $state->row(Order::class, 1)->status === 'paid')
        ->toEndUp(fn (State $state) => $state->rows(Payment::class)->count() === 1);
});

it('checks a liveness rule written with State', function () {
    $message = explorationFailure(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->fairly('cancel')
        ->toEventually(fn (State $state) => $state->row(Order::class, 1)->status === 'paid'));

    expect($message)->toContain('never becomes true');
});

it('passes a liveness rule written with State that comes true', function () {
    expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->fairly('cancel')
        ->toEventually(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled');
});

it('mixes a State rule and a subject rule on the same step', function () {
    $message = explorationFailure(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->onEveryStep(fn (PaymentScenario $before, PaymentScenario $after) => $before instanceof PaymentScenario && $after instanceof PaymentScenario)
        ->onEveryStep(fn (State $before, State $after) => $before->row(Order::class, 1)->status === $after->row(Order::class, 1)->status));

    expect($message)->toContain('onEveryStep broken');
});

it('gives State to a typed rule of a subject that is not a scenario', function () {
    expect(Order::factory()->pending())
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->row(Order::class, 1)?->status === 'broken');
});
