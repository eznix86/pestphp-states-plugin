<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class QueueLock
{
    /**
     * @var array<int, string>
     */
    private array $state = [0 => 'idle', 1 => 'idle'];

    /**
     * @var array<int, bool>
     */
    private array $served = [0 => false, 1 => false];

    /**
     * @var list<int>
     */
    private array $queue = [];

    private ?int $holder = null;

    /**
     * @param  list<int>  $waiting
     */
    public function __construct(private readonly bool $fifo = true, array $waiting = [0])
    {
        foreach ($waiting as $client) {
            $this->request($client);
        }
    }

    public function request(int $client): void
    {
        if ($this->state[$client] !== 'idle') {
            throw new NotAllowed;
        }

        $this->state[$client] = 'waiting';
        $this->queue[] = $client;
    }

    public function grant(int $client): void
    {
        if ($this->holder !== null || $this->state[$client] !== 'waiting' || ($this->fifo && $this->queue[0] !== $client)) {
            throw new NotAllowed;
        }

        $this->holder = $client;
        $this->state[$client] = 'holding';
        $this->served[$client] = true;
        $this->queue = array_values(array_diff($this->queue, [$client]));
    }

    public function release(int $client): void
    {
        if ($this->state[$client] !== 'holding') {
            throw new NotAllowed;
        }

        $this->holder = null;
        $this->state[$client] = 'idle';
    }

    public function served(int $client): bool
    {
        return $this->served[$client];
    }
}
