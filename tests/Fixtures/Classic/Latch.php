<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Latch
{
    private bool $latched = false;

    private bool $noisy = false;

    public function set(): void
    {
        if ($this->latched) {
            throw new NotAllowed;
        }

        $this->latched = true;
    }

    public function bump(): void
    {
        $this->noisy = ! $this->noisy;
    }

    public function isLatched(): bool
    {
        return $this->latched;
    }
}
