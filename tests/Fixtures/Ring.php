<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Ring
{
    private int $position = 0;

    public function step(): void
    {
        $this->position = ($this->position + 1) % 3;
    }

    public function skip(): void
    {
        $this->position = ($this->position + 2) % 3;
    }

    public function position(): int
    {
        return $this->position;
    }
}
