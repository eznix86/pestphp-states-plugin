<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final class Locks
{
    /**
     * @var array<int, list<Lock>>
     */
    private array $held = [];

    public function blocks(int $fiber, Lock $wanted): bool
    {
        foreach ($this->held as $owner => $locks) {
            if ($owner === $fiber) {
                continue;
            }

            foreach ($locks as $lock) {
                if ($lock->conflictsWith($wanted)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hold(int $fiber, Lock $lock): void
    {
        $this->held[$fiber][] = $lock;
    }

    public function forget(int $fiber, Lock $lock): void
    {
        $this->held[$fiber] = array_values(array_filter($this->held[$fiber] ?? [], fn (Lock $held): bool => $held !== $lock));
    }

    public function release(int $fiber): void
    {
        unset($this->held[$fiber]);
    }
}
