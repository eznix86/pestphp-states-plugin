<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Queue;

use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Result\Step;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\ManuallyFailedException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use Throwable;

final readonly class JobRunner
{
    public function __construct(private Application $app, private CapturedQueue $queue) {}

    public function run(PendingJob $entry, Step $step): void
    {
        $standIn = new FakeJob;
        $standIn->attempts = $entry->attempts + 1;

        if (is_object($entry->job) && method_exists($entry->job, 'setJob')) {
            $entry->job->setJob($standIn);
        }

        try {
            $this->handle($entry, $standIn);
        } catch (Throwable $e) {
            if ($e instanceof Deadlock) {
                throw $e;
            }

            if ($standIn->isDeletedOrReleased() || $standIn->hasFailed()) {
                $this->settle($entry, $standIn, $step);

                return;
            }

            if (! is_object($entry->job) || ! $this->configured($entry->job)) {
                throw $e;
            }

            $this->failed($entry, $entry->job, $e, $step);

            return;
        }

        $this->settle($entry, $standIn, $step);
    }

    private function settle(PendingJob $entry, FakeJob $standIn, Step $step): void
    {
        $job = $entry->job;

        if ($standIn->hasFailed()) {
            $e = $standIn->failedWith ?? new ManuallyFailedException;
            $step->outcome = sprintf('failed: %s', (new ReflectionClass($e))->getShortName());
            $this->giveUp($job, $e);

            return;
        }

        if ($standIn->isReleased()) {
            $this->released($entry, $standIn->releaseDelay, $step);

            return;
        }

        if ($standIn->isDeleted()) {
            $step->outcome = 'deleted';
        }

        if (is_object($job) && method_exists($job, 'dispatchNextJobInChain')) {
            $job->dispatchNextJobInChain();
        }
    }

    private function handle(PendingJob $entry, FakeJob $standIn): void
    {
        $job = $entry->job;

        if (is_object($job)) {
            if (! method_exists($job, 'handle')) {
                throw new LogicException(sprintf('The job [%s] has no handle() method.', $job::class));
            }
            $this->app->call($job->handle(...));

            return;
        }

        $instance = $this->app->make(Str::before($job, '@'));
        if (! is_object($instance)) {
            throw new LogicException(sprintf('The job [%s] did not resolve to an object.', $job));
        }
        $method = str_contains($job, '@') ? Str::after($job, '@') : (method_exists($instance, 'handle') ? 'handle' : 'fire');

        $callable = [$instance, $method];

        if (! is_callable($callable)) {
            throw new LogicException(sprintf('The job [%s] has no method [%s].', $instance::class, $method));
        }

        $this->app->call($callable, ['job' => $standIn, 'data' => $entry->data]);
    }

    private function released(PendingJob $entry, mixed $delay, Step $step): void
    {
        $tries = $this->triesOf($entry);
        $entry->attempts++;

        if ($entry->attempts < $tries) {
            $again = $this->queue->release($entry, $delay);
            $step->outcome = sprintf('released, attempt %d of %d, runs again in %s', $entry->attempts, $tries, PendingJob::duration($again->delay ?? 0));

            return;
        }

        $step->outcome = sprintf('released, gave up after %d %s', $tries, $tries === 1 ? 'try' : 'tries');
        $this->giveUp($entry->job, new MaxAttemptsExceededException(sprintf('%s has been attempted too many times.', $entry->key())));
    }

    private function failed(PendingJob $entry, object $job, Throwable $e, Step $step): void
    {
        $tries = $this->triesOf($entry);
        $name = (new ReflectionClass($e))->getShortName();
        $entry->attempts++;

        if ($entry->attempts < $tries) {
            $this->queue->requeue($entry);
            $step->outcome = sprintf('threw %s, attempt %d of %d, will retry', $name, $entry->attempts, $tries);

            return;
        }

        $step->outcome = sprintf('threw %s, gave up after %d %s', $name, $tries, $tries === 1 ? 'try' : 'tries');
        $this->giveUp($job, $e);
    }

    private function triesOf(PendingJob $entry): int
    {
        $tries = is_object($entry->job) ? $this->tries($entry->job) : null;

        return max(1, $tries);
    }

    private function giveUp(object|string $job, Throwable $e): void
    {
        if (! is_object($job)) {
            return;
        }

        if (method_exists($job, 'failed')) {
            $job->failed($e);
        }

        if (method_exists($job, 'invokeChainCatchCallbacks')) {
            $job->invokeChainCatchCallbacks($e);
        }
    }

    private function configured(object $job): bool
    {
        if ($this->tries($job) !== null) {
            return true;
        }

        if (! method_exists($job, 'failed')) {
            return false;
        }

        return ! $job instanceof CallQueuedClosure || $job->failureCallbacks !== [];
    }

    private function tries(object $job): ?int
    {
        $attributes = (new ReflectionClass($job))->getAttributes(Tries::class);

        return match (true) {
            property_exists($job, 'tries') && is_int($job->tries) => $job->tries,
            method_exists($job, 'tries') && is_int($job->tries()) => $job->tries(),
            $attributes !== [] => $attributes[0]->newInstance()->tries,
            default => null,
        };
    }
}
