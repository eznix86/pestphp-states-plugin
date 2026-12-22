<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class DiningPhilosophers
{
    private const int SEATS = 3;

    /**
     * @var array<int, int|null>
     */
    private array $forks = [0 => null, 1 => null, 2 => null];

    /**
     * @var array<int, string>
     */
    private array $state = [0 => 'hungry', 1 => 'hungry', 2 => 'hungry'];

    public function __construct(private readonly bool $lowerForkFirst = false) {}

    public function takeFirst(int $philosopher): void
    {
        $this->take($philosopher, 'hungry', 'hasFirst', $this->first($philosopher));
    }

    public function takeSecond(int $philosopher): void
    {
        $this->take($philosopher, 'hasFirst', 'eating', $this->second($philosopher));
    }

    public function finish(int $philosopher): void
    {
        if ($this->state[$philosopher] !== 'eating') {
            throw new NotAllowed;
        }

        $this->forks[$this->first($philosopher)] = null;
        $this->forks[$this->second($philosopher)] = null;
        $this->state[$philosopher] = 'done';
    }

    public function allDone(): bool
    {
        return array_unique($this->state) === ['done'];
    }

    private function take(int $philosopher, string $from, string $to, int $fork): void
    {
        if ($this->state[$philosopher] !== $from || $this->forks[$fork] !== null) {
            throw new NotAllowed;
        }

        $this->forks[$fork] = $philosopher;
        $this->state[$philosopher] = $to;
    }

    private function first(int $philosopher): int
    {
        return $this->lowerForkFirst ? min($philosopher, $this->right($philosopher)) : $philosopher;
    }

    private function second(int $philosopher): int
    {
        return $this->lowerForkFirst ? max($philosopher, $this->right($philosopher)) : $this->right($philosopher);
    }

    private function right(int $philosopher): int
    {
        return ($philosopher + 1) % self::SEATS;
    }
}
