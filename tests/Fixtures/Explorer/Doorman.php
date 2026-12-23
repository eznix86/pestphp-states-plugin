<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Doorman
{
    private int $entered = 0;

    public function __construct(private readonly Latch $latch) {}

    public function enter(): void
    {
        if (! $this->latch->open()) {
            throw new NotAllowed;
        }

        $this->entered++;
    }

    public function entered(): int
    {
        return $this->entered;
    }
}
