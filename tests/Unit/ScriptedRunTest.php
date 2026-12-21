<?php

declare(strict_types=1);

use Eznix86\PestStates\Option;
use Eznix86\PestStates\ScriptedRun;

it('takes the scheduled time and records which option it was', function () {
    $run = new ScriptedRun([], [], [], ['10:00']);
    $run->beginStep();

    expect($run->choose('time', ['09:00', '10:00']))->toBe('10:00')
        ->and($run->taken())->toBe([1]);
});

it('fails loudly when a replay time is no longer an option', function () {
    $run = new ScriptedRun([], [], [], ['11:00']);
    $run->beginStep();

    expect(fn () => $run->choose('time', ['09:00', '10:00']))->toThrow(LogicException::class, "Choice [time] changed between replays: '11:00' is no longer an option.");
});

it('fails loudly when a replay outcome is no longer an option', function () {
    $run = new ScriptedRun([], ['Gateway::charge' => ['declined']]);

    expect(fn () => $run->choose('Gateway::charge', ['ok', 'timeout']))->toThrow(LogicException::class, "Choice [Gateway::charge] changed between replays: 'declined' is no longer an option.");
});

it('follows the recorded outcomes of a label in order and repeats the last', function () {
    $run = new ScriptedRun([], ['Gateway::charge' => ['timeout', 'ok']]);
    $options = ['ok', 'declined', 'timeout'];

    expect([$run->choose('Gateway::charge', $options), $run->choose('Gateway::charge', $options), $run->choose('Gateway::charge', $options)])->toBe(['timeout', 'ok', 'ok'])
        ->and($run->taken())->toBe([2, 0, 0]);
});

it('follows a recorded schedule that fits and does not branch', function () {
    $run = new ScriptedRun([], [], [[2]]);
    $run->beginStep();

    expect($run->choose('schedule', [1, 2]))->toBe(2)
        ->and($run->divergedAt())->toBeNull()
        ->and($run->branches())->toBe([])
        ->and($run->reduces())->toBeFalse();
});

it('takes the first request when the recorded schedule stops fitting, and offers the others as branches', function () {
    $run = new ScriptedRun([], [], [[2, 3]]);
    $run->beginStep();

    expect($run->choose('schedule', [1, 2]))->toBe(2)
        ->and($run->choose('schedule', [1, 2]))->toBe(1)
        ->and($run->divergedAt())->toBe(2)
        ->and($run->branches())->toBe([['position' => 1, 'count' => 2]])
        ->and($run->reduces())->toBeTrue();
});

it('takes the option it is forced to once the recorded schedule stops fitting', function () {
    $run = new ScriptedRun([], [], [[3]], forced: [0 => 1]);
    $run->beginStep();

    expect($run->choose('schedule', [1, 2]))->toBe(2)
        ->and($run->forced())->toBe([0 => 1]);
});

it('refuses a recorded call index that is out of range', function () {
    $run = new ScriptedRun([5], []);

    expect(fn () => $run->chooseCall([Option::job(['class' => 'A', 'position' => 0, 'label' => 'job A'])]))->toThrow(LogicException::class, 'Choice [call] changed between replays: option 5 of 1.');
});

it('runs the pending job named in the script and fails when it is not pending', function () {
    $pending = [Option::job(['class' => 'A', 'position' => 0, 'label' => 'job A']), Option::job(['class' => 'B', 'position' => 1, 'label' => 'job B'])];

    expect((new ScriptedRun([['class' => 'B', 'position' => 1]], []))->chooseCall($pending))->toBe(1)
        ->and(fn () => (new ScriptedRun([['class' => 'C', 'position' => 0]], []))->chooseCall($pending))->toThrow(LogicException::class, 'No pending job [C] to run at this step.');
});

it('is exhausted once every scripted call was taken', function () {
    $run = new ScriptedRun([0], []);

    expect($run->exhausted())->toBeFalse();

    $run->chooseCall([Option::job(['class' => 'A', 'position' => 0, 'label' => 'job A'])]);

    expect($run->exhausted())->toBeTrue();
});

it('stops following the recorded schedule when the request now runs another kind of query', function () {
    $run = new ScriptedRun([], [], [[1]], kinds: [['update products']]);
    $run->beginStep();

    expect($run->schedule([1, 2], [1 => 'select products', 2 => 'update products']))->toBe(1)
        ->and($run->divergedAt())->toBe(1)
        ->and($run->branches())->toBe([['position' => 0, 'count' => 2]]);
});

it('stops following the recorded schedule when the request now touches another table', function () {
    $run = new ScriptedRun([], [], [[2]], kinds: [['update products']]);
    $run->beginStep();

    expect($run->schedule([1, 2], [1 => 'update products', 2 => 'update purchases']))->toBe(1)
        ->and($run->divergedAt())->toBe(1);
});

it('follows the recorded schedule while the kind and the table are the same', function () {
    $run = new ScriptedRun([], [], [[2]], kinds: [['update products']]);
    $run->beginStep();

    expect($run->schedule([1, 2], [1 => 'select products', 2 => 'update products']))->toBe(2)
        ->and($run->divergedAt())->toBeNull();
});

it('follows a recorded schedule that has no kinds by the request alone', function () {
    $run = new ScriptedRun([], [], [[2]]);
    $run->beginStep();

    expect($run->schedule([1, 2], [1 => 'select products', 2 => 'update products']))->toBe(2)
        ->and($run->divergedAt())->toBeNull();
});
