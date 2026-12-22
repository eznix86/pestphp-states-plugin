<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

use Eznix86\PestStates\Queue\CapturedQueue;
use Eznix86\PestStates\Queue\JobRunner;
use Eznix86\PestStates\Result\Step;
use Illuminate\Support\Facades\Bus;

final class QueueBench
{
    private int $level = 0;

    private int $next = 1;

    private CapturedQueue $queue;

    private JobLog $log;

    /**
     * @var list<int>
     */
    private array $dispatched = [];

    /**
     * @var list<int>
     */
    private array $afterCommit = [];

    /**
     * @var list<int>
     */
    private array $dropped = [];

    /**
     * @var array<int, int>
     */
    private array $tails = [];

    public function __construct()
    {
        $this->log = new JobLog;
        $this->queue = new CapturedQueue(fn (): int => $this->level, 0);
        app()->instance(JobLog::class, $this->log);
        app()->instance('queue', $this->queue);
    }

    public function dispatch(): void
    {
        $this->dispatched[] = $this->next;
        $this->queue->push(new BenchJob($this->next++));
    }

    public function dispatchFailing(): void
    {
        $this->dispatched[] = $this->next;
        $this->queue->push(new BenchJob($this->next++, fails: true));
    }

    public function dispatchAfterCommit(): void
    {
        $job = new BenchJob($this->next);
        $job->afterCommit = true;
        $this->dispatched[] = $this->next;

        if ($this->level > 0) {
            $this->afterCommit[] = $this->next;
        }

        $this->next++;
        $this->queue->push($job);
    }

    public function dispatchChain(bool $headFails): void
    {
        $head = $this->next++;
        $tail = $this->next++;
        $this->dispatched[] = $head;
        $this->dispatched[] = $tail;
        $this->tails[$tail] = $head;
        Bus::chain([new BenchJob($head, $headFails), new BenchJob($tail, after: $head)])->dispatch();
    }

    public function begin(): void
    {
        $this->level === 0 ? $this->level++ : throw new NothingToRun('already inside a transaction');
    }

    public function commit(): void
    {
        $this->level === 1 ? $this->level-- : throw new NothingToRun('no transaction');
        $this->afterCommit = [];
        $this->queue->committed($this->level);
    }

    public function rollback(): void
    {
        $this->level === 1 ? $this->level-- : throw new NothingToRun('no transaction');
        array_push($this->dropped, ...$this->afterCommit);
        $this->afterCommit = [];
        $this->queue->rolledBack($this->level);
    }

    public function runNext(int $index): void
    {
        $pending = $this->queue->pending()[$index] ?? throw new NothingToRun('no such job');
        $entry = $this->queue->take($pending['class'], $pending['position']);

        (new JobRunner(app(), $this->queue))->run($entry, new Step('job', []));
    }

    public function hasPendingJob(): bool
    {
        return $this->queue->jobs() !== [];
    }

    public function ranTwice(): bool
    {
        return $this->log->ranTwice();
    }

    public function overTries(): bool
    {
        return $this->log->overTries();
    }

    public function ranBeforePredecessor(): bool
    {
        return $this->log->ranBeforePredecessor;
    }

    public function ranAfterItsTransactionRolledBack(): bool
    {
        foreach ($this->dropped as $id) {
            if (isset($this->log->attempts[$id])) {
                return true;
            }
        }

        return false;
    }

    public function lostAJob(): bool
    {
        if ($this->level > 0) {
            return false;
        }

        $waiting = array_map(fn ($job): int => $job->job->id, $this->queue->jobs());

        foreach ($this->dispatched as $id) {
            if (! in_array($id, $waiting, true) && ! $this->log->finished($id) && ! in_array($id, $this->dropped, true) && ! $this->chained($id) && ! $this->abandoned($id)) {
                return true;
            }
        }

        return false;
    }

    private function abandoned(int $id): bool
    {
        $head = $this->tails[$id] ?? null;

        return $head !== null && $this->log->finished($head) && ! isset($this->log->succeeded[$head]);
    }

    private function chained(int $id): bool
    {
        foreach ($this->queue->jobs() as $pending) {
            foreach ($pending->job->chained ?? [] as $payload) {
                if (unserialize($payload)->id === $id) {
                    return true;
                }
            }
        }

        return false;
    }
}
