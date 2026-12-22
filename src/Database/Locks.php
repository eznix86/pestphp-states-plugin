<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final class Locks
{
    /**
     * @var array<int, list<Lock>>
     */
    private array $held = [];

    /**
     * @var array<int, Lock>
     */
    private array $queue = [];

    public function blocks(int $fiber, Lock $wanted): bool
    {
        return $this->heldAgainst($fiber, $wanted) || $this->queuedBehind($fiber, $wanted);
    }

    public function queuedBehind(int $fiber, Lock $wanted): bool
    {
        if ($this->holdsRow($fiber, $wanted)) {
            return false;
        }

        foreach ($this->queue as $waiter => $lock) {
            if ($waiter === $fiber) {
                return false;
            }

            if ($lock->conflictsWith($wanted)) {
                return true;
            }
        }

        return false;
    }

    public function wait(int $fiber, Lock $wanted): void
    {
        $this->queue[$fiber] ??= $wanted;
    }

    public function waits(int $fiber): bool
    {
        return isset($this->queue[$fiber]);
    }

    public function hold(int $fiber, Lock $lock): void
    {
        unset($this->queue[$fiber]);

        if (! array_any($this->held[$fiber] ?? [], fn (Lock $held): bool => $held->equals($lock))) {
            $this->held[$fiber][] = $lock;
        }
    }

    public function forget(int $fiber, Lock $lock): void
    {
        $this->held[$fiber] = array_values(array_filter($this->held[$fiber] ?? [], fn (Lock $held): bool => ! $held->equals($lock)));
    }

    public function release(int $fiber): void
    {
        unset($this->held[$fiber], $this->queue[$fiber]);

        foreach ($this->queue as $waiter => $lock) {
            if (! $this->heldAgainst($waiter, $lock) && ! $this->queuedBehind($waiter, $lock)) {
                $this->hold($waiter, $lock);
            }
        }
    }

    /**
     * @return array<int, list<Lock>>
     */
    public function all(): array
    {
        return $this->held;
    }

    public function heldAgainst(int $fiber, Lock $wanted): bool
    {
        return array_any($this->held, fn (array $locks, $owner): bool => $owner !== $fiber && array_any($locks, fn (Lock $lock): bool => $lock->conflictsWith($wanted)));
    }

    private function holdsRow(int $fiber, Lock $wanted): bool
    {
        return array_any($this->held[$fiber] ?? [], fn (Lock $lock): bool => $lock->table === $wanted->table && ($lock->rows === $wanted->rows || $lock->rows === '*'));
    }
}
