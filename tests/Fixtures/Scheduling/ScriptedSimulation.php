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

    /**
     * @var (Closure(int, Statement): Footprint)|null
     */
    public ?Closure $footprints = null;

    public function mark(): int
    {
        $this->log[] = 'mark';

        return ++$this->marks;
    }

    public function execute(int $id, Statement $statement, bool $transactional, Closure $run): void
    {
        $this->log[] = 'execute '.$id.($transactional ? ' transactional' : ' autocommit');
        $run();
    }

    public function footprint(int $id, Statement $statement): Footprint
    {
        return $this->footprints instanceof Closure ? ($this->footprints)($id, $statement) : Footprint::unknown();
    }

    public function commit(int $id): void
    {
        $this->log[] = 'commit '.$id;
    }

    public function executed(): void
    {
        $this->log[] = 'executed';
    }

    public function undo(int $id, int $mark): void
    {
        $this->log[] = 'undo '.$id.' '.$mark;
    }
}
