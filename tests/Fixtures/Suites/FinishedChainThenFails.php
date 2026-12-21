<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;

it('holds a finished chain whose rule breaks and then throws its own exception', function () {
    $chain = expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $counter) => $counter->count() > 0);

    throw new RuntimeException('the original failure');
});
