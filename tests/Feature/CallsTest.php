<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\CappedWallet;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\Ledger;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Shipment;
use Eznix86\PestStates\Tests\Fixtures\Vault;

it('tries every combination of the argument values', function () {
    $message = explorationFailure(fn () => expect(Ledger::class)
        ->canReceive('transfer')->with(['alice', 'bob'], [1, 10])
        ->toNever(fn (Ledger $l) => $l->last() === ['bob', 10]));

    expect($message)->toContain("transfer('bob', 10)")->toContain('after 1 step');
});

it('stops a call at its limit', function (string $limit, int $argument, bool $breaks) {
    $exploration = function () use ($limit, $argument) {
        $chain = expect(Counter::class)->canReceive('increment');
        $chain = match ($limit) {
            'none' => $chain,
            'once' => $chain->once(),
            'twice' => $chain->twice(),
            'times' => $chain->times(3),
            'atMost' => $chain->atMost()->times(3),
        };
        $chain->toNever(fn (Counter $c) => $c->count() > $argument);
    };

    expect(explorationFailure($exploration) !== '')->toBe($breaks);
})->with([
    'unlimited breaks above 1' => ['none', 1, true],
    'once stays at 1' => ['once', 1, false],
    'twice reaches 2' => ['twice', 1, true],
    'twice stays at 2' => ['twice', 2, false],
    'times(3) reaches 3' => ['times', 2, true],
    'times(3) stays at 3' => ['times', 3, false],
    'atMost()->times(3) stays at 3' => ['atMost', 3, false],
]);

it('stops at maxSteps', function () {
    $rule = fn (Counter $c) => $c->count() >= 4;

    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->maxSteps(3)->toNever($rule)))->toBe('')
        ->and(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->maxSteps(4)->toNever($rule)))->toContain('after 4 steps');
});

it('lets --steps override the maxSteps of the test', function () {
    $rule = fn (Counter $c) => $c->count() >= 2;
    Settings::$stepsOverride = 1;

    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->maxSteps(6)->toNever($rule)))->toBe('');

    Settings::$stepsOverride = 3;

    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->maxSteps(1)->toNever($rule)))->toContain('after 2 steps');
});

it('skips a state that was already seen', function () {
    expect(Counter::class)
        ->canReceive('increment')
        ->canReceive('decrement')
        ->maxSteps(4)
        ->toNever(fn () => false);

    expect(lastExploration()->states)->toBe(7);
});

it('does not count a field in the state when it is ignored', function () {
    expect(Counter::class)
        ->canReceive('increment')
        ->canReceive('decrement')
        ->ignoring('count')
        ->maxSteps(4)
        ->toNever(fn () => false);

    expect(lastExploration()->states)->toBe(1);
});

it('gives a rule with two parameters the state before and after the step', function () {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')
        ->toNever(fn (Counter $before, Counter $after) => $after->count() === $before->count() + 1));

    expect($message)->toContain('after 1 step');

    expect(Counter::class)
        ->canReceive('increment')
        ->maxSteps(3)
        ->toNever(fn (Counter $before, Counter $after) => $after->count() < $before->count());
});

it('stops a path at a refused call that changed nothing', function () {
    expect(Shipment::class)
        ->canReceive('ship')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Shipment $s) => $s->isShipped());
});

it('goes on after a refused call that changed the subject', function () {
    expect(explorationFailure(fn () => expect(Vault::class)
        ->canReceive('open')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Vault $v) => $v->attempts() > 1)))->toContain('after 2 steps');
});

it('needs the exact count on every path with once() and not with atMost()', function (bool $atMost, bool $fails) {
    $exploration = function () use ($atMost) {
        $increment = expect(Counter::class)->canReceive('increment');
        $increment = $atMost ? $increment->atMost()->once() : $increment->once();

        $increment->canReceive('decrement')->maxSteps(2)->toEndUp(fn (Counter $c) => $c->count() > -2);
    };

    expect(explorationFailure($exploration) !== '')->toBe($fails);
})->with([
    'once() calls it on every path' => [false, false],
    'atMost()->once() may skip it' => [true, true],
]);

it('keeps atMost()->times() at most n', function (int $limit, bool $fails) {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')->atMost()->times($limit)
        ->canReceive('decrement')
        ->maxSteps(3)
        ->toEndUp(fn (Counter $c) => $c->count() < 3));

    expect($message !== '')->toBe($fails);
})->with([
    'three increments reach 3' => [3, true],
    'two increments never reach 3' => [2, false],
]);

it('does not call a path stuck when it ended before every exact count was met', function (bool $exact, bool $fails) {
    $exploration = function () use ($exact) {
        $coin = expect(Gate::class)->with(jams: true)->canReceive('coin');

        $coin = $exact ? $coin->once() : $coin->atMost()->once();

        $coin->canReceive('push')->mayThrow(NotAllowed::class)->maxSteps(2)->toNeverStall();
    };

    expect(explorationFailure($exploration) !== '')->toBe($fails);
})->with([
    'exact: the jam before coin() is not a valid end' => [true, false],
    'atMost: the jam is a stall' => [false, true],
]);

it('fails with the call, the count and maxSteps when the count cannot be reached', function () {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')->times(5)
        ->maxSteps(3)
        ->toNever(fn () => false));

    expect($message)->toContain('call counts cannot be met')
        ->toContain('No path calls increment() exactly 5 times within maxSteps 3.');
});

it('fails when every path refuses the call that must happen', function () {
    $message = explorationFailure(fn () => expect(Gate::class)
        ->canReceive('push')->twice()
        ->mayThrow(NotAllowed::class)
        ->maxSteps(3)
        ->toNever(fn () => false));

    expect($message)->toContain('No path calls push() exactly 2 times within maxSteps 3. push() was always refused. Raise');
});

it('names every exact call that is always refused', function () {
    $message = explorationFailure(fn () => expect(CappedWallet::class)
        ->canReceive('deposit')->with([20])->once()
        ->canReceive('withdraw')->with([5])->once()
        ->mayThrow(NotAllowed::class)
        ->maxSteps(3)
        ->toNever(fn () => false));

    expect($message)->toContain('No path calls deposit() exactly 1 time and withdraw() exactly 1 time within maxSteps 3. deposit() and withdraw() were always refused. Raise');
});

it('names no blocker when the call is allowed and the steps run out', function () {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')->times(5)
        ->maxSteps(3)
        ->toNever(fn () => false));

    expect($message)->toContain('within maxSteps 3. Raise maxSteps');
});

it('needs a limit after atMost()', function () {
    expect(unfinishedChain(fn () => expect(Counter::class)->canReceive('increment')->atMost()->toNever(fn () => false)))
        ->toBe('atMost() must be followed by once(), twice() or times().');
});
