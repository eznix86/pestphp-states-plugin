<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Computer\Battery;
use Eznix86\PestStates\Tests\Fixtures\Computer\Computer;
use Eznix86\PestStates\Tests\Fixtures\Computer\PowerSupply;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

const LEGAL_TRANSITIONS = [
    'off' => ['booting', 'crashed'],
    'crashed' => ['booting', 'crashed'],
    'booting' => ['locked', 'crashed'],
    'locked' => ['on', 'sleeping', 'hibernating', 'restarting', 'shutting_down'],
    'on' => ['locked', 'sleeping', 'hibernating', 'restarting', 'shutting_down'],
    'sleeping' => ['locked', 'hibernating', 'crashed'],
    'hibernating' => ['locked', 'off'],
    'restarting' => ['locked', 'crashed'],
    'shutting_down' => ['off', 'crashed'],
];

function computer(array $flags = [], string ...$calls): Closure
{
    return function () use ($flags, $calls) {
        $chain = expect(Computer::class)
            ->with(...$flags)
            ->fake(PowerSupply::class, fn ($fake) => $fake->shouldReceive('isStable')->mayReturn(true, false))
            ->fake(Battery::class, fn ($fake) => $fake->shouldReceive('level')->mayReturn(80, 5));

        foreach ($calls as $call) {
            $chain = $call === 'unlock' ? $chain->canReceive($call)->with(['0000', '1234']) : $chain->canReceive($call);
        }

        return $chain->mayThrow(NotAllowed::class)->maxSteps(4);
    };
}

function onlyLegalTransitions(): Closure
{
    return fn (Computer $before, Computer $after) => $before->state() !== $after->state()
        && ! in_array($after->state(), LEGAL_TRANSITIONS[$before->state()], true);
}

const BOOT = ['powerOn', 'finishBoot', 'unlock'];

it('passes a two-parameter toNever when every transition of the computer is legal', function () {
    computer([], ...BOOT, ...['sleep', 'wake', 'hibernate', 'resume'])()->toNever(onlyLegalTransitions());
});

it('finds the shortest path to sleeping while still booting', function () {
    $message = explorationFailure(fn () => computer(['sleepWorksWhileBooting' => true], 'powerOn', 'sleep')()->toNever(onlyLegalTransitions()));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  powerOn()')
        ->toContain('2  sleep()')
        ->toContain("state: 'sleeping'")
        ->toContain('PowerSupply::isStable → true');
});

it('finds a wake call that works on a computer that is off', function () {
    $message = explorationFailure(fn () => computer(['wakeWorksFromOff' => true], 'powerOn', 'wake')()->toNever(onlyLegalTransitions()));

    expect($message)->toContain('toNever broken, after 1 step')->toContain('1  wake()');
});

it('finds a wake that skips the lock screen', function () {
    $rule = fn (Computer $before, Computer $after) => $before->state() === 'sleeping' && $after->state() === 'on';
    $calls = [...BOOT, 'sleep', 'wake'];

    $message = explorationFailure(fn () => computer(['wakeSkipsLock' => true], ...$calls)()->toNever($rule));

    expect($message)->toContain('toNever broken, after 4 steps')->toContain('wake()')->toContain("state: 'on'");

    computer([], ...$calls)()->toNever($rule);
});

it('finds the battery bug that loses unsaved work during sleep and passes once it hibernates instead', function () {
    $rule = fn (Computer $before, Computer $after) => in_array($before->state(), ['sleeping', 'hibernating'], true)
        && $before->hasUnsavedWork()
        && ! $after->hasUnsavedWork()
        && $after->state() !== 'crashed';
    $calls = [...BOOT, 'edit', 'sleep', 'wake'];

    $message = explorationFailure(fn () => computer(['lowBatteryPowersOff' => true], ...$calls)()->maxSteps(6)->toNever($rule));

    expect($message)
        ->toContain('after 6 steps')
        ->toContain('edit()')
        ->toContain('Battery::level → 5');

    computer([], ...$calls)()->maxSteps(6)->toNever($rule);
});

it('reaches the wake bug through the power button, whose meaning depends on the state', function () {
    $rule = fn (Computer $before, Computer $after) => $before->state() === 'sleeping' && $after->state() === 'on';
    $calls = ['pressPowerButton', 'finishBoot', 'unlock', 'sleep'];

    $message = explorationFailure(fn () => computer(['wakeSkipsLock' => true], ...$calls)()->maxSteps(5)->toNever($rule));

    expect($message)
        ->toContain('after 4 steps')
        ->toContain('1  pressPowerButton()')
        ->toContain('3  sleep()')
        ->toContain('4  pressPowerButton()');

    computer([], ...$calls)()->maxSteps(5)->toNever($rule);
});

it('replays the low battery path with the fake outcomes in order and fails on the buggy computer', function () {
    $replay = fn (bool $lowBatteryPowersOff) => fn () => replay(Computer::class)
        ->with(lowBatteryPowersOff: $lowBatteryPowersOff)
        ->fake(PowerSupply::class, ['isStable' => [true]])
        ->fake(Battery::class, ['level' => [5]])
        ->call('powerOn')
        ->call('finishBoot')
        ->call('unlock', '1234')
        ->call('edit')
        ->call('sleep')
        ->call('wake')
        ->toNever(fn (Computer $before, Computer $after) => $before->state() === 'sleeping' && $before->hasUnsavedWork() && $after->state() === 'off');

    expect(explorationFailure($replay(true)))->toContain('6  wake()')->toContain('Battery::level → 5');

    $replay(false)();
});
