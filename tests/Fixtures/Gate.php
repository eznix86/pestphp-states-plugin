<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Gate
{
    private string $state = 'locked';

    public function __construct(private readonly bool $jams = false) {}

    public function coin(): void
    {
        if ($this->state !== 'locked') {
            throw new NotAllowed;
        }

        $this->state = 'unlocked';
    }

    public function push(): void
    {
        $this->state = match ($this->state) {
            'unlocked' => 'locked',
            'locked' => $this->jams ? 'jammed' : throw new NotAllowed,
            default => throw new NotAllowed,
        };
    }

    public function isJammed(): bool
    {
        return $this->state === 'jammed';
    }
}
