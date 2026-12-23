<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Eznix86\PestStates\Run;
use LogicException;

final class ScriptedRun extends Run
{
    /**
     * @param  list<int>  $picks
     * @param  list<int>  $indexes
     */
    public function __construct(private array $picks = [], private array $indexes = [], bool $reducible = true)
    {
        parent::__construct([], $reducible);
    }

    public function schedule(array $options): int
    {
        $pick = array_shift($this->picks) ?? $options[0];

        return in_array($pick, $options, true) ? $pick : throw new LogicException(sprintf('Request %d is not offered, options are [%s].', $pick, implode(', ', $options)));
    }

    public function chooseIndex(string $label, int $count): int
    {
        return array_shift($this->indexes) ?? 0;
    }
}
