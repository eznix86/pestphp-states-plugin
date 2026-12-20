<?php

declare(strict_types=1);

use Carbon\Carbon;
use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Shift;
use Eznix86\PestStates\Tests\Support;

afterEach(function () {
    Clock::$probe = Carbon::class;
    Carbon::setTestNow();
});

function shiftNeverSpansTwoDays(string ...$times): Closure
{
    return fn () => expect(Shift::class)
        ->canReceive('start')->once()
        ->canReceive('end')->once()
        ->atTimes(...$times)
        ->toNever(fn (Shift $shift) => $shift->spansTwoDays());
}

it('passes when every step runs at the same time', function () {
    shiftNeverSpansTwoDays('09:00')();
});

it('finds a bug that only shows between 23:59 and 00:00', function () {
    $message = explorationFailure(shiftNeverSpansTwoDays('23:59', '00:00'));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toMatch('/1  start\(\) at (\d{4}-\d{2}-\d{2}) 23:59\s/')
        ->toMatch('/2  end\(\) at (\d{4}-\d{2}-\d{2}) 00:00\s/');

    preg_match_all('/at (\d{4}-\d{2}-\d{2}) \d{2}:\d{2}/', $message, $dates);

    expect($dates[1][0])->not->toBe($dates[1][1]);
});

it('gives Carbon the time of each step as a choice', function () {
    $message = explorationFailure(fn () => expect(Shift::class)
        ->canReceive('start')->once()
        ->atTimes('09:00', '18:30')
        ->toNever(fn (Shift $shift) => $shift->startedAt() === '18:30'));

    expect($message)->toContain('1  start() at')->toContain('18:30');
});

it('lets a time with a date move the clock to that day', function () {
    $message = explorationFailure(fn () => expect(Shift::class)
        ->canReceive('start')->once()
        ->canReceive('end')->once()
        ->atTimes('2026-01-31 23:59', '2026-02-01 00:00')
        ->toNever(fn (Shift $shift) => $shift->spansTwoDays()));

    expect($message)->toContain('start() at 2026-')->toContain('2026-01-31 23:59')->toContain('2026-02-01 00:00');
});

it('puts back the real time after the exploration, also when it fails', function () {
    Carbon::setTestNow('2020-05-05 12:00:00');

    explorationFailure(shiftNeverSpansTwoDays('23:59', '00:00'));

    expect(Carbon::now()->toDateTimeString())->toBe('2020-05-05 12:00:00');

    Carbon::setTestNow();
    shiftNeverSpansTwoDays('09:00')();

    expect(Carbon::hasTestNow())->toBeFalse();
});

it('rejects a time that cannot be read', function () {
    expect(fn () => expect(Shift::class)->canReceive('start')->atTimes('not a time')->toNever(fn () => false))
        ->toThrow(InvalidArgumentException::class, 'atTimes() takes a time of day');
});

it('writes the time of each step into the replay, and the replay fails on the bug', function () {
    Settings::$writeReplays = true;
    explorationFailure(shiftNeverSpansTwoDays('23:59', '00:00'));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))->toContain("->call('start')->at('23:59')")->toContain("->call('end')->at('00:00')");

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNever broken, after 2 steps');
});

it('replays a path at the given times', function () {
    $replay = fn (string $end) => fn () => replay(Shift::class)
        ->call('start')->at('23:59')
        ->call('end')->at($end)
        ->toNever(fn (Shift $shift) => $shift->spansTwoDays());

    expect(explorationFailure($replay('00:00')))->toContain('2  end() at');

    $replay('23:59')();
});

it('needs a Laravel app for withQueue() on a plain subject', function () {
    expect(fn () => expect(Shift::class)->canReceive('start')->withQueue()->toNever(fn () => false))
        ->toThrow(LogicException::class, 'withQueue() needs a booted Laravel app');
});

it('says what to install when Carbon is missing', function () {
    Clock::$probe = 'Missing\\Carbon';

    expect(fn () => expect(Shift::class)->canReceive('start')->atTimes('09:00')->toNever(fn () => false))
        ->toThrow(LogicException::class, 'atTimes() needs nesbot/carbon. Run: composer require nesbot/carbon --dev');
});
