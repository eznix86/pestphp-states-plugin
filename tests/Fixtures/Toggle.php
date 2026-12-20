<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Toggle
{
    private bool $on = false;

    private int $marks = 0;

    public function flip(): void
    {
        $this->on = ! $this->on;
    }

    public function mark(): void
    {
        $this->marks++;
    }

    public function isOn(): bool
    {
        return $this->on;
    }

    public function marks(): int
    {
        return $this->marks;
    }
}
