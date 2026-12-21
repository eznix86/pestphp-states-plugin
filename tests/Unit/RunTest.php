<?php

declare(strict_types=1);

use Eznix86\PestStates\Run;
use Eznix86\PestStates\ScriptedRun;
use Eznix86\PestStates\Spec\CallSpec;

it('follows the prefix and then takes the first option and records it as new', function () {
    $run = new Run([1]);

    expect($run->choose('a', ['x', 'y', 'z']))->toBe('y')
        ->and($run->exhausted())->toBeTrue()
        ->and($run->choose('b', ['p', 'q']))->toBe('p')
        ->and($run->taken())->toBe([1, 0])
        ->and($run->defaults())->toBe([['position' => 1, 'count' => 2, 'step' => 0]]);
});

it('refuses a replay whose choices changed', function () {
    $run = new Run([2]);

    expect(fn () => $run->choose('a', ['x', 'y']))->toThrow(LogicException::class, 'not deterministic');
});

it('builds the cartesian product of the argument values in order', function () {
    $call = new CallSpec('transfer', [['alice', 'bob'], [1, 5]]);

    expect($call->combinations())->toBe([['alice', 1], ['alice', 5], ['bob', 1], ['bob', 5]])
        ->and((new CallSpec('cancel'))->combinations())->toBe([[]]);
});

it('remembers which outcomes of a fake it handed out', function () {
    $run = new Run([1]);

    $run->fake('Gateway', 'charge', ['ok', 'declined'], []);

    expect($run->reachedOutcomes())->toBe(['Gateway::charge' => [1 => true]]);
});

it('hands a fake the arguments it was called with and records the call', function () {
    $run = new Run;
    $run->beginStep();

    $run->fake('Gateway', 'charge', ['ok'], [100, 'key']);

    expect($run->fakeCalls())->toHaveCount(1)
        ->and($run->fakeCalls()[0]->arguments)->toBe([100, 'key'])
        ->and($run->fakeCalls()[0]->outcome)->toBe('ok');
});

it('throws the outcome of a fake when it is an exception', function () {
    $run = new Run;

    expect(fn () => $run->fake('Gateway', 'charge', [new RuntimeException('timeout')], []))->toThrow(RuntimeException::class, 'timeout');
});

it('forgets the fake calls of the step before when a new step begins', function () {
    $run = new Run;
    $run->fake('Gateway', 'charge', ['ok'], []);
    $run->beginStep();

    expect($run->fakeCalls())->toBe([]);
});

it('refuses a choice with no option', function () {
    expect(fn () => (new Run)->choose('empty', []))->toThrow(LogicException::class, 'Choice [empty] has no options.');
});

it('reduces races, unlike a replay of a script', function () {
    expect((new Run)->reduces())->toBeTrue()
        ->and((new ScriptedRun([], []))->reduces())->toBeFalse();
});
