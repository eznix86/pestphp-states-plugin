<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\InsufficientFunds;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

it('finds the shortest path to a negative balance', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->canReceive('deposit')->with([5])
        ->canReceive('withdraw')->with([5, 10])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)
        ->toContain('after 1 step')
        ->toContain('1  withdraw(5)')
        ->toContain('balance: -5')
        ->toContain('Rule broken: toNever(fn (Wallet $w) => $w->balance() < 0)')
        ->not->toContain('Hint:');
});

it('reports the method line when no fake explains where it broke', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->canReceive('withdraw')->with([5])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)->toContain('tests/Fixtures/Wallet.php:')->toContain('withdraw()');
});

it('passes not->toNever when a path breaks the rule', function () {
    expect(Wallet::class)
        ->canReceive('withdraw')->with([5])
        ->not->toNever(fn (Wallet $w) => $w->balance() < 0);
});

it('fails not->toNever when no path breaks the rule', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->with(guarded: true)
        ->canReceive('withdraw')->with([5])
        ->mayThrow(InsufficientFunds::class)
        ->not->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)->toContain('not->toNever found no bug')->toContain('none exists within the limits');
});

it('passes a guarded wallet when refusals are listed', function () {
    expect(Wallet::class)
        ->with(balance: 3, guarded: true)
        ->canReceive('deposit')->with([1, 5])
        ->canReceive('withdraw')->with([5, 10])
        ->mayThrow(InsufficientFunds::class)
        ->toNever(fn (Wallet $w) => $w->balance() < 0);
});

it('fails with the call trace when an exception is not listed in mayThrow', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->with(guarded: true)
        ->canReceive('withdraw')->with([5])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)
        ->toContain('unexpected exception')
        ->toContain('new Wallet(guarded: true)')
        ->toContain('InsufficientFunds at tests/Fixtures/Wallet.php:')
        ->toContain('Not listed in mayThrow(), so this is treated as a bug.');
});

it('takes constructor arguments by position or by name', function () {
    $named = explorationFailure(fn () => expect(Wallet::class)->with(balance: 3)->canReceive('withdraw')->with([5])->toNever(fn (Wallet $w) => $w->balance() < 0));
    $positional = explorationFailure(fn () => expect(Wallet::class)->with(3)->canReceive('withdraw')->with([5])->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($named)->toContain('balance: -2')->and($positional)->toContain('balance: -2');
});

it('explores a copy of an instance and leaves the original untouched', function () {
    $wallet = new Wallet(10);

    expect(explorationFailure(fn () => expect($wallet)->canReceive('withdraw')->with([15])->toNever(fn (Wallet $w) => $w->balance() < 0)))
        ->toContain('instance of Wallet')
        ->toContain('balance: -5');
    expect($wallet->balance())->toBe(10);
});

it('names the class and method when canReceive lists a method the subject does not have', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->canReceive('depositt')->with([5])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)->toContain('Call to undefined method '.Wallet::class.'::depositt().');
});
