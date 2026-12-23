<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Database\Connection;

final class RealBackend implements Backend
{
    /**
     * @var array<int, Connection>
     */
    private array $requests = [];

    public function __construct(private readonly RealConnections $real) {}

    public function start(Scheduler $scheduler, int $requests): void
    {
        foreach (range(1, $requests) as $id) {
            $connection = $this->real->request();
            Scheduler::attach($connection);

            assert($connection instanceof ProbingMySqlConnection || $connection instanceof ProbingMariaDbConnection || $connection instanceof ProbingPostgresConnection);
            $connection->onBlocked = $scheduler->stall(...);
            $connection->onDeadlock = $scheduler->deadlocked(...);

            $this->requests[$id] = $connection;
        }
    }

    public function enter(int $id): void
    {
        $this->real->use($this->requests[$id]);
    }

    public function owns(Connection $connection): bool
    {
        return in_array($connection, $this->requests, true);
    }

    public function abort(int $id, ?int $mark): void
    {
        $connection = $this->requests[$id];

        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
    }

    public function level(int $id): int
    {
        return $this->requests[$id]->transactionLevel();
    }

    public function probes(): bool
    {
        return true;
    }

    public function committed(Closure $look): void
    {
        $this->real->use($this->real->main());
        $look();
    }

    public function finish(): void
    {
        foreach ($this->requests as $connection) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }

        $this->real->use($this->real->main());
        $this->requests = [];
    }
}
