<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

use Carbon\Carbon;

final class Shift
{
    private ?string $startedOn = null;

    private ?string $endedOn = null;

    private ?string $startedAt = null;

    public function start(): void
    {
        $this->startedOn = Carbon::now()->toDateString();
        $this->startedAt = Carbon::now()->format('H:i');
    }

    public function end(): void
    {
        $this->endedOn = Carbon::now()->toDateString();
    }

    public function spansTwoDays(): bool
    {
        return $this->startedOn !== null && $this->endedOn !== null && $this->startedOn !== $this->endedOn;
    }

    public function startedAt(): ?string
    {
        return $this->startedAt;
    }
}
