<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Closure;
use Eznix86\PestStates\Database\Scheduler;
use Illuminate\Database\Connection;

trait ScriptsBackend
{
    /**
     * @var list<string>
     */
    public array $log = [];

    /**
     * @var array<int, int>
     */
    public array $levels = [];

    public bool $probing = false;

    public function __construct(public readonly Connection $connection) {}

    public function start(Scheduler $scheduler, int $requests): void
    {
        Scheduler::attach($this->connection);
        $this->log[] = 'start '.$requests;
    }

    public function enter(int $id): void
    {
        $this->log[] = 'enter '.$id;
    }

    public function owns(Connection $connection): bool
    {
        return $connection === $this->connection;
    }

    public function abort(int $id, ?int $mark): void
    {
        $this->log[] = 'abort '.$id.' '.($mark ?? 'none');
    }

    public function probes(): bool
    {
        return $this->probing;
    }

    public function level(int $id): int
    {
        return $this->levels[$id] ?? $this->connection->transactionLevel();
    }

    public function committed(Closure $look): void
    {
        $this->log[] = 'committed';
        $look();
    }

    public function finish(): void
    {
        $this->log[] = 'finish';
    }
}
