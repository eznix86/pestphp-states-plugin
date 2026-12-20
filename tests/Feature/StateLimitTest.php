<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\StateSpaceTooLarge;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Computer\Battery;
use Eznix86\PestStates\Tests\Fixtures\Computer\Computer;
use Eznix86\PestStates\Tests\Fixtures\Computer\PowerSupply;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Pest\Expectation;

const EVERY_CALL = ['powerOn', 'finishBoot', 'lock', 'unlock', 'edit', 'sleep', 'wake', 'hibernate', 'resume', 'restart', 'shutdown', 'finishShutdown', 'pressPowerButton', 'unplug'];

function wideComputer(): Expectation
{
    $chain = expect(Computer::class)
        ->fake(PowerSupply::class, fn ($fake) => $fake->shouldReceive('isStable')->mayReturn(true, false))
        ->fake(Battery::class, fn ($fake) => $fake->shouldReceive('level')->mayReturn(80, 5));

    foreach (EVERY_CALL as $call) {
        $chain = $call === 'unlock' ? $chain->canReceive($call)->with(['0000', '1234']) : $chain->canReceive($call);
    }

    return $chain->mayThrow(NotAllowed::class);
}

it('stops a wide exploration at maxStates() and says how far it got', function () {
    $message = '';

    try {
        wideComputer()->maxSteps(4)->maxStates(5)->toNever(fn () => false);
    } catch (StateSpaceTooLarge $e) {
        $message = $e->getMessage();
    }

    expect($message)
        ->toContain('6 states explored at depth')
        ->toContain('maxStates(5)')
        ->toContain('Lower maxSteps()');
});

it('takes the state limit from states()->maxStates() for a folder', function () {
    Settings::folder('/virtual/limits', 4, 7);

    expect(Settings::maxStates('/virtual/limits/ATest.php', null))->toBe(7)
        ->and(Settings::maxStates('/virtual/limits/ATest.php', 9))->toBe(9)
        ->and(Settings::maxStates('/elsewhere/ATest.php', null))->toBe(Settings::DEFAULT_MAX_STATES);
});

it('has a default state limit that a normal exploration stays far under', function () {
    expect(Settings::DEFAULT_MAX_STATES)->toBe(100000);

    wideComputer()->maxSteps(2)->toNever(fn () => false);
});

it('stops before PHP runs out of memory', function () {
    Settings::$memoryLimit = memory_get_usage() + 1048576;
    $message = '';

    try {
        wideComputer()->maxSteps(4)->toNever(fn () => false);
    } catch (StateSpaceTooLarge $e) {
        $message = $e->getMessage();
    }

    expect($message)
        ->toContain('states explored at depth')
        ->toContain('of its')
        ->toContain('memory limit')
        ->toContain('Lower maxSteps()');
});

it('refuses a state limit below one', function () {
    expect(fn () => wideComputer()->maxStates(0))->toThrow(LogicException::class, 'maxStates() takes at least 1 state.');
});

it('builds no new mock class for a fake on a second exploration', function () {
    wideComputer()->maxSteps(2)->toNever(fn () => false);
    $classes = count(get_declared_classes());

    wideComputer()->maxSteps(2)->toNever(fn () => false);

    expect(count(get_declared_classes()))->toBe($classes);
});

it('does not count a state again because a fake of an interface was rebuilt', function () {
    wideComputer()->maxSteps(4)->toNever(fn () => false);

    expect(Stats::all()[array_key_last(Stats::all())]['states'])->toBe(11);
});
