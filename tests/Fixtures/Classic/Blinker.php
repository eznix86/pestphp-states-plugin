<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

final class Blinker
{
    private bool $on = false;

    public function flip(): void
    {
        $this->on = ! $this->on;
    }

    public function isOn(): bool
    {
        return $this->on;
    }
}
