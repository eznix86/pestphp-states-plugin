<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class LostUpdate
{
    private int $stored = 0;

    private ?int $holder = null;

    /**
     * @var array<int, int|null>
     */
    private array $read = [0 => null, 1 => null];

    /**
     * @var array<int, bool>
     */
    private array $done = [0 => false, 1 => false];

    public function __construct(private readonly bool $locked = false) {}

    public function read(int $client): void
    {
        if ($this->read[$client] !== null || $this->done[$client] || ($this->locked && $this->holder !== null)) {
            throw new NotAllowed;
        }

        $this->holder = $this->locked ? $client : null;
        $this->read[$client] = $this->stored;
    }

    public function write(int $client): void
    {
        $seen = $this->read[$client] ?? throw new NotAllowed;

        $this->stored = $seen + 1;
        $this->read[$client] = null;
        $this->done[$client] = true;
        $this->holder = null;
    }

    public function stored(): int
    {
        return $this->stored;
    }

    public function finished(): bool
    {
        return ! in_array(false, $this->done, true);
    }
}
