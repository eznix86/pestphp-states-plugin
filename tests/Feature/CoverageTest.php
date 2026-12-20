<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\CappedWallet;
use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Toggle;
use Eznix86\PestStates\Tests\Support;

function coverageNotes(): array
{
    return Stats::all()[array_key_last(Stats::all())]['notes'];
}

function walletWithADeadValue(): Closure
{
    return fn () => expect(CappedWallet::class)
        ->canReceive('deposit')->with([5, 20])
        ->canReceive('withdraw')->with([5])
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (CappedWallet $w) => $w->balance() > 10);
}

it('notes a call value that is refused in every state, and does not fail the test', function () {
    walletWithADeadValue()();

    expect(coverageNotes())->toBe(['Calls never allowed, always refused: deposit(20)']);
});

it('notes a call the exact counts leave no room for', function () {
    Settings::$stepsOverride = 2;
    expect(Toggle::class)->canReceive('flip')->canReceive('mark')->twice()->toNever(fn (Toggle $t) => $t->marks() > 2);

    expect(coverageNotes())->toBe(['Calls never offered: flip()']);
});

it('notes a fake outcome no path reaches', function () {
    expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $c) => false);

    expect(coverageNotes())->toBe(['Fake outcomes never reached: PaymentGateway::charge → \'ok\', PaymentGateway::charge → \'declined\'']);
});

it('has no note when every call and outcome was used', function () {
    expect(CappedWallet::class)
        ->canReceive('deposit')->with([5])
        ->canReceive('withdraw')->with([5])
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (CappedWallet $w) => $w->balance() > 10);

    expect(coverageNotes())->toBe([]);
});

it('fails on a note with strict() on the chain', function () {
    $message = explorationFailure(fn () => walletWithADeadValue()()->strict());

    expect($message)
        ->toContain('strict(): the test leaves part of its model unused')
        ->toContain('Calls never allowed, always refused: deposit(20)')
        ->toContain('strict() fails the test on these notes');
});

it('passes a strict test that has no note', function () {
    expect(CappedWallet::class)
        ->canReceive('deposit')->with([5])
        ->canReceive('withdraw')->with([5])
        ->mayThrow(NotAllowed::class)
        ->strict()
        ->toNever(fn (CappedWallet $w) => $w->balance() > 10);

    expect(coverageNotes())->toBe([]);
});

it('turns strict on for a configured folder, and lets a folder stay loose', function () {
    Settings::strictFolder('/virtual/strict');

    expect(Settings::strict('/virtual/strict/ATest.php', null))->toBeTrue()
        ->and(Settings::strict('/virtual/loose/ATest.php', null))->toBeFalse()
        ->and(Settings::strict('/virtual/strict/ATest.php', false))->toBeFalse();
});

it('does not change the pass or fail of a test without strict', function () {
    walletWithADeadValue()();

    expect(Stats::all()[array_key_last(Stats::all())]['complete'])->toBeTrue();
});

it('prints the notes after the run, under the name of the test', function () {
    [$code, $output] = Support::pest(['tests/Fixtures/Suites/DeadValue.php']);

    expect($code)->toBe(0)
        ->and($output)->toContain('Coverage notes:')
        ->and($output)->toContain('it never fills a wallet')
        ->and($output)->toContain('Calls never allowed, always refused: deposit(20)');
});

it('prints the notes of a parallel run too', function () {
    [$code, $output] = Support::pest(['tests/Fixtures/Suites/DeadValue.php', '--parallel', '--processes=2']);

    expect($code)->toBe(0)->and($output)->toContain('Coverage notes:')->and($output)->toContain('deposit(20)');
});
