<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

use Eznix86\PestStates\Database\Lock;
use Eznix86\PestStates\Database\Locks;

final class LockTable
{
    private const int PROBE = 99;

    private Locks $locks;

    /**
     * @var array<int, array<string, true>>
     */
    private array $granted = [];

    private bool $refusedWithoutCause = false;

    public function __construct()
    {
        $this->locks = new Locks;
    }

    public function acquire(int $request, string $row, string $mode): bool
    {
        $lock = new Lock('items', $row, $mode === 'exclusive');

        if (isset($this->granted[$request][$row.':'.$mode])) {
            return true;
        }

        if ($this->locks->blocks($request, $lock)) {
            $this->refusedWithoutCause = $this->refusedWithoutCause || ! $this->heldByAnother($request, $row, $mode);

            return false;
        }

        $this->locks->hold($request, $lock);
        $this->granted[$request][$row.':'.$mode] = true;

        return true;
    }

    public function commit(int $request): void
    {
        $this->locks->release($request);
        unset($this->granted[$request]);
    }

    public function rollback(int $request): void
    {
        $this->locks->release($request);
        unset($this->granted[$request]);
    }

    public function blocksOthers(): bool
    {
        return $this->locks->blocks(self::PROBE, new Lock('items', 'a', true)) || $this->locks->blocks(self::PROBE, new Lock('items', 'b', true));
    }

    public function exclusiveHolders(string $row): int
    {
        return count(array_filter($this->granted, fn (array $locks): bool => isset($locks[$row.':exclusive'])));
    }

    public function sharedNextToExclusive(string $row): bool
    {
        foreach ($this->granted as $owner => $locks) {
            foreach ($this->granted as $other => $held) {
                if ($owner !== $other && isset($locks[$row.':exclusive']) && isset($held[$row.':shared'])) {
                    return true;
                }
            }
        }

        return false;
    }

    public function leaks(): bool
    {
        foreach (['a', 'b'] as $row) {
            $someoneHolds = array_filter($this->granted, fn (array $locks): bool => isset($locks[$row.':exclusive']) || isset($locks[$row.':shared'])) !== [];

            if (! $someoneHolds && $this->locks->blocks(self::PROBE, new Lock('items', $row, true))) {
                return true;
            }
        }

        return false;
    }

    public function refusedWithoutCause(): bool
    {
        return $this->refusedWithoutCause;
    }

    private function heldByAnother(int $request, string $row, string $mode): bool
    {
        foreach ($this->granted as $owner => $locks) {
            if ($owner === $request) {
                continue;
            }

            if (isset($locks[$row.':exclusive']) || ($mode === 'exclusive' && isset($locks[$row.':shared']))) {
                return true;
            }
        }

        return false;
    }
}
