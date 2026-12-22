<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Holder;

it('starts every path from the subject as given, even when it holds a closure and a nested object', function () {
    expect(new Holder)
        ->canReceive('bump')->twice()
        ->toNever(fn (Holder $holder) => $holder->counter->count() > 2);
});

it('tells that a nested object of a subject with a closure changed on the path that changed it', function () {
    $message = explorationFailure(fn () => expect(new Holder)
        ->canReceive('bump')->once()
        ->toNever(fn (Holder $holder) => $holder->counter->count() > 0));

    expect($message)->toContain('toNever broken, after 1 step');
});
