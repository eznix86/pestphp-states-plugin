<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Closure;
use Eznix86\PestStates\Database\Footprint;
use Eznix86\PestStates\Database\Simulation;
use Eznix86\PestStates\Database\Statement;

final class ScriptedSimulation implements Simulation
{
    use ScriptsBackend;

    private int $marks = 0;

    public function mark(): int
    {
        return ++$this->marks;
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
}
