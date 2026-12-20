<?php

declare(strict_types=1);

use Eznix86\PestStates\Run;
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
