<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Counter;

it('has no rules', function () {
    expect(Counter::class)->canReceive('increment');
});
