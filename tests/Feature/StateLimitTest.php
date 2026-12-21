<?php

declare(strict_types=1);

use Eznix86\PestStates\Folders;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\SizeGuard;
use Eznix86\PestStates\StateSpaceTooLarge;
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
    $folders = new Folders;
    $folders->add('/virtual/limits', 4, 7);

    expect($folders->maxStates('/virtual/limits/ATest.php', null))->toBe(7)
        ->and($folders->maxStates('/virtual/limits/ATest.php', 9))->toBe(9)
        ->and($folders->maxStates('/elsewhere/ATest.php', null))->toBe(Settings::DEFAULT_MAX_STATES);
});

it('explores a wide state space under the default state limit', function () {
    wideComputer()->maxSteps(2)->toNever(fn () => false);

    expect(lastExploration()->states)->toBeGreaterThan(1);
});

it('allows 100000 states by default and stops at one more', function () {
    $guard = new SizeGuard;
    $guard->check(100000, 3);

    expect(fn () => $guard->check(100001, 3))->toThrow(StateSpaceTooLarge::class, 'over the limit of maxStates(100000)');
});

it('stops before PHP runs out of memory', function () {
    $message = '';

    try {
        (new SizeGuard(Settings::DEFAULT_MAX_STATES, memoryLimit: memory_get_usage()))->check(3, 2);
    } catch (StateSpaceTooLarge $e) {
        $message = $e->getMessage();
    }

    expect($message)
        ->toContain('3 states explored at depth 2')
        ->toContain('of its')
        ->toContain('memory limit')
        ->toContain('Lower maxSteps()');
});

it('reads a memory limit in bytes, kilobytes, megabytes and gigabytes, and none for -1', function (string $ini, ?int $bytes) {
    expect(SizeGuard::bytes($ini))->toBe($bytes);
})->with([
    'bytes' => ['1024', 1024],
    'kilobytes' => ['2k', 2048],
    'megabytes' => ['128M', 134217728],
    'gigabytes' => ['2g', 2147483648],
    'unlimited' => ['-1', null],
    'empty' => ['', null],
]);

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

    expect(lastExploration()->states)->toBe(11);
});
