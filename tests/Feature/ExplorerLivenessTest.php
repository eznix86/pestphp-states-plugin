<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Toggle;

it('fails an eventually rule when every path ends before the condition holds', function () {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')->once()
        ->fairly('increment')
        ->toEventually(fn (Counter $counter): bool => $counter->count() >= 2));

    expect($message)->toContain('toEventually not met');
});

it('passes an eventually rule when every path ends with the condition holding', function () {
    expect(Counter::class)
        ->canReceive('increment')->twice()
        ->fairly('increment')
        ->toEventually(fn (Counter $counter): bool => $counter->count() >= 2);
});

it('prints the loop that never reaches a call with an exact count', function () {
    $message = explorationFailure(fn () => expect(Toggle::class)
        ->canReceive('flip')
        ->canReceive('mark')->once()
        ->fairly('flip')
        ->toEventually(fn (Toggle $toggle): bool => $toggle->marks() >= 1));

    expect($message)
        ->toContain('then 2 steps repeat')
        ->toMatch('/1  flip\(\)/')
        ->toMatch('/2  flip\(\)/');
});

it('prints the steps of the loop, not a call that only the exact counts allow', function () {
    $message = explorationFailure(fn () => expect(Toggle::class)
        ->canReceive('flip')
        ->canReceive('mark')->twice()
        ->fairly('flip')
        ->toEventually(fn (Toggle $toggle): bool => $toggle->marks() >= 2));

    expect($message)
        ->toContain('then 2 steps repeat')
        ->toMatch('/1  flip\(\)\s+on: true/')
        ->toMatch('/2  flip\(\)\s+on: false/')
        ->not->toContain('mark()    marks');
});

it('checks a liveness rule on a subject that refuses some calls', function () {
    expect(Gate::class)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->fairly('coin', 'push')
        ->toAlwaysEventually(fn (Gate $gate): bool => ! $gate->isJammed());
});
