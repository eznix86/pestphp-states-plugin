<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;

interface Simulation extends Backend
{
    public function mark(): int;

    public function execute(int $id, Statement $statement, bool $transactional, Closure $run): void;

    public function footprint(int $id, Statement $statement): Footprint;

    public function commit(int $id): void;

    public function executed(): void;

    public function undo(int $id, int $mark): void;
}
