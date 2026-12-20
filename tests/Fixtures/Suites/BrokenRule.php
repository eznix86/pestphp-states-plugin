<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;

it('never counts to two', function () {
    expect(Counter::class)
        ->canReceive('increment')
        ->toNever(fn (Counter $c) => $c->count() >= 2);
});
