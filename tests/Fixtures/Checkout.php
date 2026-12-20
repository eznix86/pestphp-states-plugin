<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Checkout
{
    private string $status = 'new';

    /**
     * @var array<string, true>
     */
    private array $charges = [];

    /**
     * @var list<string>
     */
    private array $log = [];

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly bool $idempotent = false,
        private readonly bool $cancellableAfterDecline = false,
    ) {}

    public function pay(int $amount): void
    {
        if ($this->status !== 'new') {
            throw new NotAllowed;
        }

        $this->attempt($amount);
    }

    public function retry(int $amount): void
    {
        if ($this->status !== 'unknown') {
            throw new NotAllowed;
        }

        $this->attempt($amount);
    }

    public function cancel(): void
    {
        $open = in_array($this->status, ['new', 'unknown'], true) || ($this->cancellableAfterDecline && $this->status === 'declined');

        if (! $open) {
            throw new NotAllowed;
        }

        $this->status = 'cancelled';
    }

    public function chargeCount(): int
    {
        return count($this->charges);
    }

    public function isSettled(): bool
    {
        return in_array($this->status, ['paid', 'cancelled'], true);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * @return list<string>
     */
    public function log(): array
    {
        return $this->log;
    }

    private function attempt(int $amount): void
    {
        $key = $this->idempotent ? 'order' : 'attempt-'.(count($this->charges) + 1);
        $this->charges[$key] = true;

        try {
            $result = $this->gateway->charge($amount, $key);
        } catch (TimeoutException) {
            $this->status = 'unknown';
            $this->log[] = 'timeout';

            return;
        }

        $this->log[] = $result;
        $this->status = $result === 'ok' ? 'paid' : 'declined';
    }
}
