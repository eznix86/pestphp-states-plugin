<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Vault
{
    private int $attempts = 0;

    public function open(): void
    {
        $this->attempts++;

        throw new NotAllowed;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }
}
