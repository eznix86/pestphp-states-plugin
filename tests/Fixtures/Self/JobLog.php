<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

final class JobLog
{
    /**
     * @var array<int, int>
     */
    public array $attempts = [];

    /**
     * @var array<int, int>
     */
    public array $succeeded = [];

    /**
     * @var array<int, int>
     */
    public array $tries = [];

    public bool $ranBeforePredecessor = false;

    public function started(int $id, int $tries, ?int $after): void
    {
        $this->attempts[$id] = ($this->attempts[$id] ?? 0) + 1;
        $this->tries[$id] = $tries;

        if ($after !== null && ! isset($this->succeeded[$after])) {
            $this->ranBeforePredecessor = true;
        }
    }

    public function succeeded(int $id): void
    {
        $this->succeeded[$id] = ($this->succeeded[$id] ?? 0) + 1;
    }

    public function ranTwice(): bool
    {
        return array_filter($this->succeeded, fn (int $count): bool => $count > 1) !== [];
    }

    public function overTries(): bool
    {
        foreach ($this->attempts as $id => $attempts) {
            if ($attempts > $this->tries[$id]) {
                return true;
            }
        }

        return false;
    }

    public function finished(int $id): bool
    {
        return isset($this->succeeded[$id]) || ($this->attempts[$id] ?? 0) >= ($this->tries[$id] ?? PHP_INT_MAX);
    }
}
