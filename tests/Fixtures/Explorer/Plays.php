<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

final class Plays
{
    private int $steps = 0;

    private int $rests = 0;

    public function __construct()
    {
        PlayLog::record();
    }

    public function go(): void
    {
        $this->steps++;
    }

    public function rest(): void
    {
        $this->rests++;
    }

    public function noop(): void {}

    public function rests(): int
    {
        return $this->rests;
    }

    public function steps(): int
    {
        return $this->steps;
    }
}
