<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;

it('holds a chain with no rules and then throws its own exception', function () {
    $chain = expect(Counter::class)->canReceive('increment');

    throw new RuntimeException('the original failure');
});
