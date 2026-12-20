<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Subscription\BillingGateway;
use Eznix86\PestStates\Tests\Fixtures\Subscription\Subscription;

function subscription(mixed ...$flags): Closure
{
    return fn () => expect(Subscription::class)
        ->with(...$flags)
        ->fake(BillingGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('start')->once()
        ->canReceive('renew')->atMost()->once()
        ->canReceive('retry')->atMost()->once()
        ->canReceive('cancel')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->atTimes('2026-01-01 09:00', '2026-01-05 09:00', '2026-01-20 09:00')
        ->maxSteps(4);
}

it('finds a charge during the trial when the trial end is ignored, at the time of the step', function () {
    $message = explorationFailure(fn () => subscription(chargesBeforeTrialEnds: true)()
        ->toNever(fn (Subscription $subscription) => $subscription->chargedDuringTrial()));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  start() at 2026-01-')
        ->toContain('2  renew() at 2026-01-')
        ->toContain('BillingGateway::charge');
});

it('refuses a renewal before the trial end and charges after it', function () {
    subscription()()->toNever(fn (Subscription $subscription) => $subscription->chargedDuringTrial());

    subscription()()->not->toNever(fn (Subscription $subscription) => $subscription->status() === 'active');
});

it('finds access that stays granted after a cancellation with whenever()->toEndUp()', function () {
    $message = explorationFailure(fn () => subscription(keepsAccessAfterCancel: true)()
        ->whenever(fn (Subscription $subscription) => $subscription->status() === 'cancelled')
        ->toEndUp(fn (Subscription $subscription) => ! $subscription->hasAccess()));

    expect($message)
        ->toContain('toEndUp not true at the end of a path')
        ->toContain('cancel()')
        ->toContain("status: 'cancelled'");
});

it('takes access away from a cancelled subscription on every path', function () {
    subscription()()
        ->whenever(fn (Subscription $subscription) => $subscription->status() === 'cancelled')
        ->toEndUp(fn (Subscription $subscription) => ! $subscription->hasAccess());
});

it('lets a declined charge reach past_due and a retry recover it', function () {
    subscription()()
        ->whenever(fn (Subscription $subscription) => $subscription->status() === 'past_due')
        ->toEndUp(fn (Subscription $subscription) => in_array($subscription->status(), ['active', 'cancelled', 'past_due'], true));

    expect(explorationFailure(fn () => subscription()()
        ->toNever(fn (Subscription $before, Subscription $after) => $before->status() === 'past_due' && $after->status() === 'active')))
        ->toContain("status: 'active'")
        ->toContain('retry()');
});
