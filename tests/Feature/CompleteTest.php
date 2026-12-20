<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\CappedWallet;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Ring;
use Eznix86\PestStates\Tests\Fixtures\Toggle;

function lastRun(): array
{
    return Stats::all()[array_key_last(Stats::all())];
}

function cappedWallet(): Closure
{
    return fn () => expect(CappedWallet::class)
        ->canReceive('deposit')->with([5])
        ->canReceive('withdraw')->with([5])
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (CappedWallet $w) => $w->balance() > 10);
}

it('says complete when every reachable state was reached', function () {
    cappedWallet()();

    expect(lastRun()['complete'])->toBeTrue()->and(lastRun()['states'])->toBe(3);
});

it('stays complete under any deeper --steps', function (int $steps) {
    Settings::$stepsOverride = $steps;
    cappedWallet()();

    expect(lastRun()['complete'])->toBeTrue()->and(lastRun()['states'])->toBe(3);
})->with([3, 4, 6, 10, 30]);

it('says bounded when maxSteps cuts a counter that never stops growing', function (int $steps) {
    Settings::$stepsOverride = $steps;
    expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $c) => $c->count() < 0);

    expect(lastRun()['complete'])->toBeFalse()->and(lastRun()['states'])->toBe($steps);
})->with([2, 5, 9]);

it('says bounded when the steps are too few to finish a wallet', function () {
    Settings::$stepsOverride = 1;
    cappedWallet()();

    expect(lastRun()['complete'])->toBeFalse();
});

it('says complete for a path that ends by itself', function () {
    expect(Counter::class)->canReceive('increment')->times(2)->toNever(fn (Counter $c) => $c->count() > 2);

    expect(lastRun()['complete'])->toBeTrue();
});

it('does not call a state exhausted because an exact count trimmed its calls', function () {
    Settings::$stepsOverride = 2;
    expect(Toggle::class)->canReceive('flip')->canReceive('mark')->once()->toNever(fn (Toggle $t) => $t->marks() > 1);

    expect(lastRun()['complete'])->toBeFalse();
});

it('is complete with an exact count once the steps are enough', function (int $steps) {
    Settings::$stepsOverride = $steps;
    expect(Toggle::class)->canReceive('flip')->canReceive('mark')->once()->toNever(fn (Toggle $t) => $t->marks() > 1);

    expect(lastRun()['complete'])->toBeTrue()->and(lastRun()['states'])->toBe(4);
})->with([3, 4, 8]);

it('does not make a looping path an end for toEndUp', function (int $steps) {
    Settings::$stepsOverride = $steps;

    expect(fn () => expect(Ring::class)->canReceive('step')->canReceive('skip')->toEndUp(fn (Ring $r) => $r->position() !== 2))->not->toThrow(Exception::class)
        ->and(lastRun()['complete'])->toBeTrue();
})->with([2, 3, 6]);

it('still fails toEndUp at a path that really ends, whatever the steps', function (int $steps) {
    Settings::$stepsOverride = $steps;

    expect(explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->times(2)->toEndUp(fn (Counter $c) => $c->count() === 3)))
        ->toContain('toEndUp not true at the end of a path');
})->with([2, 3, 10]);
