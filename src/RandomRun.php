<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Random\Randomizer;

final class RandomRun extends Run
{
    public function __construct(private readonly Randomizer $random)
    {
        parent::__construct();
    }

    public function exhausted(): bool
    {
        return false;
    }

    public function reduces(): bool
    {
        return false;
    }

    protected function index(string $label, int $count): int
    {
        return $this->random->getInt(0, $count - 1);
    }
}
