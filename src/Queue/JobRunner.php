<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Queue;

use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Result\Step;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use Throwable;

final readonly class JobRunner
{
    public function __construct(private Application $app, private CapturedQueue $queue) {}

    public function run(PendingJob $entry, Step $step): void
    {
        try {
            $this->handle($entry);
        } catch (Throwable $e) {
            if ($e instanceof Deadlock || ! is_object($entry->job) || ! $this->configured($entry->job)) {
                throw $e;
            }

            $this->failed($entry, $entry->job, $e, $step);

            return;
        }

        if (is_object($entry->job) && method_exists($entry->job, 'dispatchNextJobInChain')) {
            $entry->job->dispatchNextJobInChain();
        }
    }

    private function handle(PendingJob $entry): void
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

        $this->app->call($callable, ['job' => null, 'data' => $entry->data]);
    }

    private function failed(PendingJob $entry, object $job, Throwable $e, Step $step): void
    {
        $tries = max(1, $this->tries($job) ?? 1);
        $name = (new ReflectionClass($e))->getShortName();
        $entry->attempts++;

        if ($entry->attempts < $tries) {
            $this->queue->requeue($entry);
            $step->outcome = sprintf('threw %s, attempt %d of %d, will retry', $name, $entry->attempts, $tries);

            return;
        }

        $step->outcome = sprintf('threw %s, gave up after %d %s', $name, $tries, $tries === 1 ? 'try' : 'tries');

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
