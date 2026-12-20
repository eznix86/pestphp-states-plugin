<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

it('never stalls', function () {
    expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Gate $g) => false)
        ->toEndUp(fn (Gate $g) => true)
        ->toNeverStall();
});
