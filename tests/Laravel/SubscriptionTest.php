<?php

declare(strict_types=1);

use Carbon\Carbon;
use Eznix86\PestStates\Tests\Fixtures\Laravel\RenewalCharge;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Subscription;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

afterEach(fn () => Carbon::setTestNow());

const SUBSCRIPTION_TRANSITIONS = [
    'trial' => ['active', 'cancelled'],
    'active' => ['past_due', 'cancelled'],
    'past_due' => ['active', 'cancelled'],
    'cancelled' => [],
];

function subscriptionLifecycle(bool $checksTrialEnd, bool $revokesAccess): Closure
{
    return fn () => expect(Subscription::factory()->trialing())
        ->canReceive('convert')->with([$checksTrialEnd])->atMost()->once()
        ->canReceive('failPayment')->atMost()->once()
        ->canReceive('recover')->atMost()->once()
        ->canReceive('cancel')->with([$revokesAccess])->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->atTimes('2026-01-05 00:00:00', '2026-01-20 00:00:00')
        ->maxSteps(4);
}

function onlyLegalSubscriptionTransitions(): Closure
{
    return fn (Subscription $before, Subscription $after) => $before->status !== $after->status
        && ! in_array($after->status, SUBSCRIPTION_TRANSITIONS[$before->status], true);
}

function activeBeforeTrialEnds(): Closure
{
    return fn (Subscription $before, Subscription $after) => $before->status === 'trial' && $after->status === 'active' && now()->lt($after->trial_ends_at);
}

it('moves a subscription row from trial to active, past_due and cancelled through legal transitions only', function () {
    subscriptionLifecycle(checksTrialEnd: true, revokesAccess: true)()->toNever(onlyLegalSubscriptionTransitions());
});

it('finds a conversion before the trial end with atTimes()', function () {
    $message = explorationFailure(fn () => subscriptionLifecycle(checksTrialEnd: false, revokesAccess: true)()->toNever(activeBeforeTrialEnds()));

    expect($message)
        ->toContain('toNever broken, after 1 step')
        ->toContain('1  convert(false) at 2026-01-05')
        ->toContain("status: 'active'");
});

it('passes atTimes() once the conversion checks the trial end', function () {
    subscriptionLifecycle(checksTrialEnd: true, revokesAccess: true)()->toNever(activeBeforeTrialEnds());
});

function renewalAfterCancel(bool $guarded): Closure
{
    return fn () => expect(Subscription::factory()->active())
        ->withQueue()
        ->watching(RenewalCharge::class)
        ->canReceive('renewLater')->with([$guarded])->once()
        ->canReceive('cancel')->with([true])->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Subscription $subscription) => $subscription->renewalCharges()->where('charged_while', 'cancelled')->exists());
}

it('finds a renewal charge that withQueue() runs after the cancel', function () {
    $message = explorationFailure(renewalAfterCancel(guarded: false));

    expect($message)
        ->toContain('toNever broken, after 3 steps')
        ->toMatch('/1  renewLater\(false\)\s+queue: \[ChargeRenewal\]/')
        ->toContain('2  cancel(true)')
        ->toContain('3  job ChargeRenewal')
        ->toContain('renewal_charges: 1');
});

it('passes withQueue() once the renewal job skips a cancelled subscription', function () {
    renewalAfterCancel(guarded: true)();
});

function simultaneousRenewals(bool $locked): Closure
{
    return fn () => expect(Subscription::factory()->active())
        ->canReceive('renew')->with([1], [$locked])->concurrently(2)->once()
        ->mayThrow(NotAllowed::class)
        ->watching(RenewalCharge::class)
        ->toNever(fn (Subscription $subscription) => $subscription->renewalCharges()->count() > 1);
}

it('finds a double renewal when two requests renew the same row with concurrently()', function () {
    $message = explorationFailure(simultaneousRenewals(locked: false));

    expect($message)
        ->toContain('renew(1, false) ×2, running at the same time')
        ->toContain('renewal_charges: 2')
        ->toContain('Lock the row with ->lockForUpdate()');
});

it('stops the double renewal when the row is read with lockForUpdate', function () {
    simultaneousRenewals(locked: true)();
});

function cancelledEndsWithoutAccess(bool $revokesAccess): Closure
{
    return fn () => expect(Subscription::factory()->active())
        ->canReceive('failPayment')->atMost()->once()
        ->canReceive('cancel')->with([$revokesAccess])->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->whenever(fn (Subscription $subscription) => $subscription->status === 'cancelled')
        ->toEndUp(fn (Subscription $subscription) => ! $subscription->access);
}

it('finds a cancelled subscription that keeps its access with whenever()->toEndUp()', function () {
    $message = explorationFailure(cancelledEndsWithoutAccess(revokesAccess: false));

    expect($message)
        ->toContain('toEndUp not true at the end of a path')
        ->toContain('1  failPayment()')
        ->toContain('2  cancel(false)')
        ->toContain("status: 'cancelled'");
});

it('passes whenever()->toEndUp() once cancel always revokes access', function () {
    cancelledEndsWithoutAccess(revokesAccess: true)();
});
