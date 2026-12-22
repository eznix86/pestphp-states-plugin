<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Peterson
{
    /**
     * @var array<int, string>
     */
    private array $at = [0 => 'idle', 1 => 'idle'];

    /**
     * @var array<int, bool>
     */
    private array $flag = [0 => false, 1 => false];

    private int $turn = 0;

    public function __construct(private readonly bool $givesWay = true, private readonly bool $usesTurn = true) {}

    public function raise(int $process): void
    {
        $this->move($process, 'idle', 'raised');
        $this->flag[$process] = true;
    }

    public function giveWay(int $process): void
    {
        $this->move($process, 'raised', 'waiting');
        $this->turn = $this->givesWay ? 1 - $process : $process;
    }

    public function enter(int $process): void
    {
        $free = ! $this->flag[1 - $process] || ($this->usesTurn && $this->turn === $process);

        if (! $free) {
            throw new NotAllowed;
        }

        $this->move($process, 'waiting', 'critical');
    }

    public function leave(int $process): void
    {
        $this->move($process, 'critical', 'idle');
        $this->flag[$process] = false;
    }

    public function isWaiting(int $process): bool
    {
        return in_array($this->at[$process], ['raised', 'waiting'], true);
    }

    public function isCritical(int $process): bool
    {
        return $this->at[$process] === 'critical';
    }

    private function move(int $process, string $from, string $to): void
    {
        if ($this->at[$process] !== $from) {
            throw new NotAllowed;
        }

        $this->at[$process] = $to;
    }
}
