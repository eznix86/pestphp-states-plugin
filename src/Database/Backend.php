<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Database\Connection;

interface Backend
{
    public function start(Scheduler $scheduler, int $requests): void;

    public function enter(int $id): void;

    public function owns(Connection $connection): bool;

    public function mark(): int;

    public function execute(int $id, Statement $statement, bool $transactional, Closure $run): void;

    public function footprint(int $id, Statement $statement): Footprint;

    public function commit(int $id): void;

    public function executed(): void;

    public function undo(int $id, int $mark): void;

    public function abort(int $id, ?int $mark): void;

    public function probes(): bool;

    public function finish(): void;
}
