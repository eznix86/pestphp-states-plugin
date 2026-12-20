<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Subscription;

use Carbon\Carbon;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Subscription
{
    private string $status = 'new';

    private ?string $trialEnd = null;

    private ?string $chargedAt = null;

    public function __construct(
        private readonly BillingGateway $billing,
        private readonly bool $keepsAccessAfterCancel = false,
        private readonly bool $chargesBeforeTrialEnds = false,
    ) {}

    public function start(): void
    {
        $this->from('new');
        $this->status = 'trial';
        $this->trialEnd = Carbon::now()->addDays(14)->toDateTimeString();
    }

    public function renew(): void
    {
        $this->from('trial');

        if (! $this->chargesBeforeTrialEnds && Carbon::now()->toDateTimeString() < $this->trialEnd) {
            throw new NotAllowed;
        }

        $this->charge();
    }

    public function retry(): void
    {
        $this->from('past_due');
        $this->charge();
    }

    public function cancel(): void
    {
        $this->from('trial', 'active', 'past_due');
        $this->status = 'cancelled';
    }

    public function status(): string
    {
        return $this->status;
    }

    public function hasAccess(): bool
    {
        return in_array($this->status, ['trial', 'active', 'past_due'], true)
            || ($this->keepsAccessAfterCancel && $this->status === 'cancelled');
    }

    public function chargedDuringTrial(): bool
    {
        return $this->chargedAt !== null && $this->chargedAt < $this->trialEnd;
    }

    private function charge(): void
    {
        $this->chargedAt ??= Carbon::now()->toDateTimeString();
        $this->status = $this->billing->charge(999) === 'ok' ? 'active' : 'past_due';
    }

    private function from(string ...$statuses): void
    {
        if (! in_array($this->status, $statuses, true)) {
            throw new NotAllowed;
        }
    }
}
