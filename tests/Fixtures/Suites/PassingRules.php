<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

it('keeps three rules in one exploration', function () {
    expect(Gate::class)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Gate $g) => false)
        ->toEndUp(fn (Gate $g) => true)
        ->toNeverStall();
});

it('counts', function () {
    expect(Counter::class)->canReceive('increment')->times(2)->toNever(fn (Counter $c) => $c->count() > 2);
});
