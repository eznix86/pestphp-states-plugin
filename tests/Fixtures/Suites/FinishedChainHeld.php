<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;

it('holds a finished chain whose rule breaks', function () {
    $chain = expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $counter) => $counter->count() > 0);
});
