<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Queue;

use Carbon\Carbon;
use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use LogicException;

final class CapturedQueue implements Factory, Queue
{
    /**
     * @var list<PendingJob>
     */
    private array $jobs = [];

    /**
     * @var list<array{job: PendingJob, level: int}>
     */
    private array $deferred = [];

    private ?string $connectionName = null;

    /**
     * @param  Closure(): int  $level
     */
    public function __construct(private readonly Closure $level, private readonly int $base) {}

    /**
     * @return list<PendingJob>
     */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /**
     * @return list<array{class: string, position: int, label: string}>
     */
    public function pending(): array
    {
        $seen = [];
        $pending = [];

        foreach ($this->jobs as $job) {
            $seen[$job->key()] = ($seen[$job->key()] ?? -1) + 1;
            $pending[] = ['class' => $job->key(), 'position' => $seen[$job->key()], 'label' => $job->label()];
        }

        return $pending;
    }

    public function take(string $key, int $position): PendingJob
    {
        $seen = -1;

        foreach ($this->jobs as $index => $job) {
            if ($job->key() === $key && ++$seen === $position) {
                array_splice($this->jobs, $index, 1);

                return $job;
            }
        }

        throw new LogicException(sprintf('No pending job [%s] at position %d.', $key, $position));
    }

    public function requeue(PendingJob $job): void
    {
        $this->jobs[] = $job;
    }

    public function release(PendingJob $entry, mixed $delay): PendingJob
    {
        $due = $this->due($delay);
        $again = new PendingJob(
            $entry->job,
            $entry->data,
            $entry->queue,
            $entry->connection,
            $due,
            $due instanceof Carbon ? max(0, $due->getTimestamp() - Carbon::now()->getTimestamp()) : null,
        );
        $again->attempts = $entry->attempts;
        $this->jobs[] = $again;

        return $again;
    }

    public function committed(int $level): void
    {
        $released = [];
        $kept = [];

        foreach ($this->deferred as $entry) {
            if ($level <= $this->base) {
                $released[] = $entry['job'];
            } else {
                $kept[] = ['job' => $entry['job'], 'level' => min($entry['level'], $level)];
            }
        }

        $this->deferred = $kept;
        array_push($this->jobs, ...$released);
    }

    public function rolledBack(int $level): void
    {
        $this->deferred = array_values(array_filter($this->deferred, fn (array $entry): bool => $entry['level'] <= $level));
    }

    public function dropDeferred(): void
    {
        $this->deferred = [];
    }

    public function connection($name = null): self
    {
        $view = new self($this->level, $this->base);
        $view->jobs = &$this->jobs;
        $view->deferred = &$this->deferred;
        $view->connectionName = is_string($name) ? $name : null;

        return $view;
    }

    public function size($queue = null): int
    {
        return count($this->jobs);
    }

    public function pendingSize($queue = null): int
    {
        return count($this->jobs);
    }

    public function delayedSize($queue = null): int
    {
        return count(array_filter($this->jobs, fn (PendingJob $job): bool => $job->due instanceof Carbon));
    }

    public function reservedSize($queue = null): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null): ?int
    {
        return null;
    }

    public function push($job, $data = '', $queue = null): mixed
    {
        return $this->capture($job, $data, $queue, $this->delayOf($job));
    }

    public function pushOn($queue, $job, $data = ''): mixed
    {
        return $this->push($job, $data, $queue);
    }

    /**
     * @param  array<mixed>  $options
     */
    public function pushRaw($payload, $queue = null, array $options = []): mixed
    {
        throw new LogicException('withQueue() captures job objects and class names. A raw payload was pushed.');
    }

    public function later($delay, $job, $data = '', $queue = null): mixed
    {
        return $this->capture($job, $data, $queue, $delay);
    }

    public function laterOn($queue, $delay, $job, $data = ''): mixed
    {
        return $this->later($delay, $job, $data, $queue);
    }

    /**
     * @param  array<mixed>  $jobs
     */
    public function bulk($jobs, $data = '', $queue = null): mixed
    {
        foreach ($jobs as $job) {
            $this->capture($job, $data, $queue, $this->delayOf($job));
        }

        return null;
    }

    public function pop($queue = null): mixed
    {
        return null;
    }

    public function getConnectionName(): string
    {
        return $this->connectionName ?? 'states';
    }

    public function setConnectionName($name): self
    {
        return $this;
    }

    private function delayOf(mixed $job): mixed
    {
        return is_object($job) && property_exists($job, 'delay') ? $job->delay : null;
    }

    private function capture(mixed $job, mixed $data, mixed $queue, mixed $delay): mixed
    {
        if (! is_object($job) && ! is_string($job)) {
            throw new LogicException('withQueue() captures job objects and class names.');
        }

        $due = $this->due($delay);
        $pending = new PendingJob(
            $job,
            $data,
            is_string($queue) ? $queue : $this->property($job, 'queue'),
            $this->connectionName ?? $this->property($job, 'connection'),
            $due,
            $due instanceof Carbon ? max(0, $due->getTimestamp() - Carbon::now()->getTimestamp()) : null,
        );

        $level = ($this->level)();

        if ($level > $this->base && $this->afterCommit($job)) {
            $this->deferred[] = ['job' => $pending, 'level' => $level];

            return null;
        }

        $this->jobs[] = $pending;

        return null;
    }

    private function property(mixed $job, string $name): ?string
    {
        $value = is_object($job) ? get_object_vars($job)[$name] ?? null : null;

        return is_string($value) ? $value : null;
    }

    private function afterCommit(mixed $job): bool
    {
        return $job instanceof ShouldQueueAfterCommit || (is_object($job) && property_exists($job, 'afterCommit') && $job->afterCommit === true);
    }

    private function due(mixed $delay): ?Carbon
    {
        return match (true) {
            $delay instanceof DateTimeInterface => Carbon::instance($delay),
            $delay instanceof DateInterval => Carbon::now()->add($delay),
            is_numeric($delay) => Carbon::now()->addSeconds((int) $delay),
            default => null,
        };
    }
}
