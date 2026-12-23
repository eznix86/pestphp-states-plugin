<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Database\Pruned;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Thrower
{
    private int $moves = 0;

    public function stall(): never
    {
        $this->moves++;

        throw new Deadlock;
    }

    public function prune(): never
    {
        $this->moves++;

        throw new Pruned;
    }

    public function refuse(): never
    {
        $this->moves++;

        throw new NotAllowed;
    }

    public function moves(): int
    {
        return $this->moves;
    }
}
