<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Closure;
use Eznix86\PestStates\Database\Scheduler;
use Illuminate\Database\Connection;

trait ScriptsBackend
{
    public function __construct(public readonly Connection $connection) {}

    public function start(Scheduler $scheduler, int $requests): void
    {
        Scheduler::attach($this->connection);
    }

    public function enter(int $id): void {}

    public function owns(Connection $connection): bool
    {
        return $connection === $this->connection;
    }

    public function abort(int $id, ?int $mark): void {}

    public function probes(): bool
    {
        return false;
    }

    public function level(int $id): int
    {
        return $this->connection->transactionLevel();
    }

    public function committed(Closure $look): void
    {
        $look();
    }

    public function finish(): void {}
}
