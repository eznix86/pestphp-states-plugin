<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Counter;

it('uses the maxSteps set with states()->maxSteps() for this folder', function () {
    expect(Settings::maxSteps(__FILE__, null))->toBe(4);

    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $c) => $c->count() >= 4)))
        ->toContain('after 4 steps');
    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $c) => $c->count() >= 5)))->toBe('');
});
