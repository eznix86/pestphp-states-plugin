<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;

interface Backend
{
    public function start(Scheduler $scheduler, int $requests): void;

    public function enter(int $id): void;

    public function owns(Connection $connection): bool;

    public function mark(): int;

    public function record(int $id, Statement $statement): void;

    public function undo(int $id, int $mark): void;

    public function abort(int $id, ?int $mark): void;

    public function probes(): bool;

    public function finish(): void;
}
