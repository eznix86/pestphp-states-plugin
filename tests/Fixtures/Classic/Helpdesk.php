<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Helpdesk
{
    /**
     * @var array<int, string>
     */
    private array $status = [0 => 'new', 1 => 'new'];

    /**
     * @var list<int>
     */
    private array $queue = [];

    public function __construct(private readonly bool $keepsEveryTicket = false) {}

    public function submit(int $ticket): void
    {
        if ($this->status[$ticket] !== 'new') {
            throw new NotAllowed;
        }

        $this->status[$ticket] = 'open';
        $this->queue = $this->keepsEveryTicket ? [...$this->queue, $ticket] : [$ticket];
    }

    public function answer(): void
    {
        $ticket = array_shift($this->queue) ?? throw new NotAllowed;

        $this->status[$ticket] = 'answered';
    }

    public function isOpen(int $ticket): bool
    {
        return $this->status[$ticket] === 'open';
    }

    public function isAnswered(int $ticket): bool
    {
        return $this->status[$ticket] === 'answered';
    }
}
