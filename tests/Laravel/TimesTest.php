<?php

declare(strict_types=1);

use Carbon\Carbon;
use Eznix86\PestStates\Tests\Fixtures\Shift;

it('moves now() and Carbon with the explorer in a Laravel app', function () {
    $message = explorationFailure(fn () => expect(Shift::class)
        ->canReceive('start')->once()
        ->canReceive('end')->once()
        ->atTimes('23:59', '00:00')
        ->toNever(fn (Shift $shift) => $shift->spansTwoDays()));

    expect($message)->toContain('toNever broken, after 2 steps')->toContain('23:59')->toContain('00:00')
        ->and(Carbon::hasTestNow())->toBeFalse();
});
