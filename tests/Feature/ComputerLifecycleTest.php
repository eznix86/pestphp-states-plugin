<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Computer\Battery;
use Eznix86\PestStates\Tests\Fixtures\Computer\Computer;
use Eznix86\PestStates\Tests\Fixtures\Computer\PowerSupply;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

function powerCycle(bool $crashedBootHangs = false): Closure
{
    return fn () => expect(Computer::class)
        ->with(crashedBootHangs: $crashedBootHangs)
        ->fake(PowerSupply::class, fn ($fake) => $fake->shouldReceive('isStable')->mayReturn(true, false))
        ->fake(Battery::class, fn ($fake) => $fake->shouldReceive('level')->mayReturn(80))
        ->canReceive('powerOn')
        ->canReceive('finishBoot')
        ->canReceive('pressPowerButton')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(3);
}

it('finds a boot that hangs after a power loss with toNeverStall(unless:)', function () {
    $message = explorationFailure(fn () => powerCycle(crashedBootHangs: true)()
        ->toNeverStall(unless: fn (Computer $computer) => $computer->state() === 'off'));

    expect($message)
        ->toContain('toNeverStall: stuck, after 2 steps')
        ->toContain('PowerSupply::isStable → false')
        ->toContain("state: 'booting'")
        ->toContain('all throw. The subject cannot move forward.');
});

it('does not call a computer stuck when a power loss can always be followed by another boot', function () {
    powerCycle()()->toNeverStall(unless: fn (Computer $computer) => $computer->state() === 'off');
});

function workThenShutdown(bool $shutdownWaitsForUnsavedWork = false): Closure
{
    return fn () => expect(Computer::class)
        ->with(shutdownWaitsForUnsavedWork: $shutdownWaitsForUnsavedWork)
        ->fake(PowerSupply::class, fn ($fake) => $fake->shouldReceive('isStable')->mayReturn(true))
        ->fake(Battery::class, fn ($fake) => $fake->shouldReceive('level')->mayReturn(80))
        ->canReceive('powerOn')->once()
        ->canReceive('finishBoot')->once()
        ->canReceive('unlock')->with(['1234'])->once()
        ->canReceive('edit')->once()
        ->canReceive('shutdown')->once()
        ->canReceive('finishShutdown')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->maxSteps(6)
        ->whenever(fn (Computer $computer) => $computer->state() === 'shutting_down')
        ->toEndUp(fn (Computer $computer) => $computer->state() === 'off');
}

it('finds a shutdown that waits for unsaved work forever with whenever()->toEndUp()', function () {
    $message = explorationFailure(workThenShutdown(shutdownWaitsForUnsavedWork: true));

    expect($message)
        ->toContain('toEndUp not true at the end of a path, after 5 steps')
        ->toContain('edit()')
        ->toContain('shutdown()')
        ->toContain("state: 'shutting_down'");
});

it('lets a shutdown finish on every path where it started', function () {
    workThenShutdown()();
});
