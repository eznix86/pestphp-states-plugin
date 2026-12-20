<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ChargeRenewal implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public readonly int $subscriptionId, public readonly bool $guarded = false) {}

    public function handle(): void
    {
        $subscription = Subscription::query()->findOrFail($this->subscriptionId);

        if ($this->guarded && $subscription->status === 'cancelled') {
            return;
        }

        $subscription->renewalCharges()->create(['period' => $subscription->period + 1, 'charged_while' => $subscription->status]);
        $subscription->update(['period' => $subscription->period + 1]);
    }
}
