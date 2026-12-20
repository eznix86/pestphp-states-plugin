<?php

declare(strict_types=1);

use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Tests\Fixtures\Ledger;

mutates(CallSpec::class);

it('tries every combination of the values it is given', function () {
    $message = explorationFailure(fn () => expect(Ledger::class)
        ->canReceive('transfer')->with(['alice', 'bob'], [1, 10])
        ->toNever(fn (Ledger $ledger) => $ledger->last() === ['bob', 10]));

    expect($message)->toContain("transfer('bob', 10)");
});

it('tries a call that takes no value once', function () {
    expect((new CallSpec('transfer'))->combinations())->toBe([[]]);
});

it('tries one combination per value of a single argument', function () {
    expect((new CallSpec('deposit', [[1, 2, 3]]))->combinations())->toBe([[1], [2], [3]]);
});

it('crosses every value of every argument in order', function () {
    expect((new CallSpec('transfer', [['a', 'b'], [1, 2]]))->combinations())->toBe([['a', 1], ['a', 2], ['b', 1], ['b', 2]]);
});
