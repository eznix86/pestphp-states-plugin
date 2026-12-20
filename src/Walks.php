<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Random\Engine\Mt19937;
use Random\Randomizer;

final readonly class Walks
{
    public function __construct(public int $count, public int $seed) {}

    public function randomizer(): Randomizer
    {
        return new Randomizer(new Mt19937($this->seed));
    }
}
