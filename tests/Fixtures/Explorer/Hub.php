<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Hub
{
    private int $position = 0;

    public function enter(int $spoke): void
    {
        if ($this->position !== 0) {
            throw new NotAllowed;
        }

        $this->position = $spoke;
    }

    public function next(): void
    {
        if ($this->position === 0) {
            throw new NotAllowed;
        }

        $this->position = $this->position % 4 + 1;
    }

    public function position(): int
    {
        return $this->position;
    }
}
