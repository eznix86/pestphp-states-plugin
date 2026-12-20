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
            $connection->beforeExecuting(static fn (string $sql, array $bindings, Connection $executing) => $scheduler->intercept($sql, $bindings, $executing));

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

    public function mark(): int
    {
        return 0;
    }

    public function execute(int $id, Statement $statement, bool $transactional, Closure $run): void
    {
        $run();
    }

    public function footprint(int $id, Statement $statement): Footprint
    {
        return Footprint::unknown();
    }

    public function commit(int $id): void {}

    public function executed(): void {}

    public function undo(int $id, int $mark): void {}

    public function abort(int $id, ?int $mark): void
    {
        $connection = $this->requests[$id];

        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
    }

    public function probes(): bool
    {
        return true;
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
