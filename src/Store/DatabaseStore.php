<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use Eznix86\PestStates\Calls;
use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Database\Counters;
use Eznix86\PestStates\Database\Identities;
use Eznix86\PestStates\Database\RealBackend;
use Eznix86\PestStates\Database\RealConnections;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Database\SimulatedBackend;
use Eznix86\PestStates\Database\Tables;
use Eznix86\PestStates\Database\Writes;
use Eznix86\PestStates\Laravel;
use Eznix86\PestStates\Queue\CapturedQueue;
use Eznix86\PestStates\Queue\JobRunner;
use Eznix86\PestStates\Result\FakeCall;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\State;
use Eznix86\PestStates\Support\MethodCall;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use LogicException;
use Throwable;

final class DatabaseStore implements Store
{
    private Spec $spec;

    private Run $run;

    private Connection $connection;

    private Application $app;

    private int $level = 0;

    private ?Counters $counters = null;

    private ?RealConnections $real = null;

    private bool $checked = false;

    private Identities $identities;

    private ?Clock $clock = null;

    private Tables $tables;

    private Snapshot $snapshot;

    private bool $started = false;

    private readonly Ambient $ambient;

    private readonly Subjects $subjects;

    private readonly QueueWiring $queue;

    private readonly Writes $writes;

    private readonly Writes $called;

    private readonly Writes $seeded;

    public function __construct()
    {
        $this->ambient = new Ambient;
        $this->subjects = new Subjects;
        $this->queue = new QueueWiring;
        $this->writes = new Writes(true);
        $this->called = new Writes(false);
        $this->seeded = new Writes(false);
    }

    public function start(Spec $spec, Run $run): void
    {
        $this->stop();
        $this->ambient->save();

        $this->spec = $spec;
        $this->run = $run;
        $this->app = Laravel::app();
        $this->real = $spec->connection === null ? null : new RealConnections($this->app, $spec->connection);

        $events = $this->app->make(Dispatcher::class);
        $this->called->listen($events);
        $this->seeded->listen($events);
        $this->seeded->forget();

        if ($this->real instanceof RealConnections) {
            $this->connection = $this->real->main();
            $this->writes->forget();
            $this->writes->listen($events);

            try {
                $this->real->reseed($this->reseeded($spec), ! $this->checked);
            } catch (Throwable $e) {
                $this->real->release();
                $this->real = null;

                throw $e;
            }

            $this->checked = true;
        } else {
            $this->connection = $this->connectionFor($spec);
            $this->level = $this->connection->transactionLevel();
            $this->counters ??= new Counters($this->connection);
            $this->connection->beginTransaction();
        }

        $this->identities = new Identities($this->connection);
        $this->snapshot = new Snapshot($spec->ignoring, $this->identities);
        $this->started = true;
        $this->ambient->capture($this->app);
        $this->subjects->open($spec, $run, $this->app);

        if ($spec->queue) {
            $this->queue->bind($this->app, $this->connection);
        }

        $this->clock = $spec->times === [] && ! $spec->queue ? null : new Clock;
        $this->ambient->wire($spec);
        $this->seeded->during($this->subjects->create(...));
        $this->tables = Tables::of($this->connection, $this->subjects->model(), $this->watched(), $spec->ignoring, $this->identities);
    }

    public function call(Step $step, ?Closure $atCommit = null): void
    {
        $this->called->during(fn () => $this->perform($step, $atCommit));
    }

    public function unwatchedWrites(): array
    {
        return $this->started ? array_values(array_diff($this->called->tables(), $this->tables->names)) : [];
    }

    private function perform(Step $step, ?Closure $atCommit): void
    {
        $this->called->forgetSite();
        $this->clock?->apply($step);
        $scope = $this->ambient->scope();
        $requests = array_map(fn (int $id): Closure => $this->request($step, $scope, $id), range(1, $step->times));

        if ($step->times === 1 && ! $this->spec->mayCrash) {
            $requests[0]();

            return;
        }

        $backend = $this->real instanceof RealConnections ? new RealBackend($this->real) : new SimulatedBackend($this->connection);
        $failures = (new Scheduler($this->connection, $this->run, $step, $this->spec->mayCrash, $backend, $scope, $atCommit))->run($requests);
        $this->queue->queue()?->dropDeferred();

        foreach ($failures as $failure) {
            if (! $this->spec->isRefusal($failure)) {
                throw $failure;
            }
        }

        if ($failures !== [] && count($failures) === $step->times) {
            throw array_values($failures)[0];
        }
    }

    public function subject(): object
    {
        return $this->subjects->subject();
    }

    public function current(): ?object
    {
        return $this->subjects->current();
    }

    public function state(): State
    {
        return new State($this->tables->names, $this->tables->raw(...), $this->calls(), $this->queueView(), $this->clockView());
    }

    public function frozenState(): State
    {
        return State::frozen($this->tables->names, $this->tables->raw(...), $this->calls(), $this->queueView(), $this->clockView());
    }

    private function calls(): Calls
    {
        return new Calls(array_map(fn (FakeSpec $fake): string => $fake->class, $this->spec->fakes), $this->run->history(...));
    }

    private function queueView(): ?Closure
    {
        return $this->spec->queue ? $this->jobs(...) : null;
    }

    private function clockView(): ?Closure
    {
        return $this->clock instanceof Clock ? $this->clock->now(...) : null;
    }

    public function copy(): ?object
    {
        return $this->subjects->copy();
    }

    public function jobs(): array
    {
        return $this->queue->queue()?->pending() ?? [];
    }

    public function fingerprint(): string
    {
        $queue = $this->queue->queue();
        $tables = $this->tables->fingerprint().$this->callCounts(); // @pest-mutate-ignore: ConcatSwitchSides
        $subject = $this->subjects->model() instanceof Model ? '' : $this->snapshot->fingerprint($this->subjects->service());
        $jobs = $queue instanceof CapturedQueue ? $this->snapshot->fingerprint((object) ['jobs' => $queue->jobs()]) : '';

        return md5($tables.$subject.$jobs.($this->clock?->fingerprint() ?? '').$this->ambient->fingerprint());
    }

    private function callCounts(): string
    {
        if (! $this->subjects->isScenario()) {
            return ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
        }

        $counts = array_count_values(array_map(fn (FakeCall $call): string => serialize([$call->class, $call->method, $call->outcomeKey()]), $this->run->history()));
        ksort($counts);

        return serialize($counts);
    }

    public function snapshot(): array
    {
        $model = $this->subjects->model();
        $queue = $this->queue->queue();
        $own = $model instanceof Model ? array_map($this->snapshot->short(...), $this->tables->attributes($this->subjects->fresh($model))) : $this->snapshot->display($this->subjects->service());

        $jobs = $queue instanceof CapturedQueue ? ['queue' => '['.implode(', ', array_map(fn (array $job): string => preg_replace('/^job /', '', $job['label']) ?? $job['label'], $queue->pending())).']'] : [];

        return $own + $jobs + $this->tables->cells($this->snapshot, $model?->getTable());
    }

    public function lastWrite(): ?array
    {
        return $this->subjects->isScenario() ? $this->called->site() : null;
    }

    public function stop(): void
    {
        if ($this->started) {
            $this->started = false;
            $this->finishDatabase();
        }

        $this->queue->release();
        $this->clock?->restore();
        $this->clock = null;
        $this->subjects->close();
        $this->ambient->restore();
    }

    private function finishDatabase(): void
    {
        if ($this->real instanceof RealConnections) {
            try {
                $this->real->reseed(array_values(array_unique([...$this->reseeded($this->spec), ...$this->writes->tables()])));
            } finally {
                $this->real->release();
                $this->real = null;
            }

            return;
        }

        $this->connection->rollBack($this->level);
        $this->counters?->restore();
    }

    /**
     * @return list<string>
     */
    private function watched(): array
    {
        return array_values(array_unique([...$this->spec->watching, ...$this->seeded->tables()]));
    }

    /**
     * @return list<string>
     */
    private function reseeded(Spec $spec): array
    {
        $model = $spec->subject instanceof Factory ? $spec->subject->modelName() : null;

        return Tables::of($this->connection, $model === null ? null : new $model, $spec->watching, $spec->ignoring, new Identities($this->connection))->names;
    }

    private function request(Step $step, Scope $scope, int $id): Closure
    {
        if ($step->job !== null) {
            $queue = $this->queue->queue() ?? throw new LogicException('withQueue() is not on, so there is no job to run.');
            $entry = $queue->take($step->job, $step->position);
            $this->clock?->advance($entry->due, $step);
            $runner = new JobRunner($this->app, $queue);

            return function () use ($runner, $entry, $step): void {
                $runner->run($entry, $step);
            };
        }

        $target = $this->subjects->target($step, $scope, $id);
        ['method' => $method, 'arguments' => $arguments] = $step->request($id);

        $invocation = new Invocation($this->app);

        return fn (): mixed => MethodCall::invoke($target, $method, $invocation->arguments($target, $method, $arguments));
    }

    private function connectionFor(Spec $spec): Connection
    {
        $model = $spec->subject instanceof Factory ? $spec->subject->modelName() : null;
        $name = $model === null ? null : (new $model)->getConnectionName();

        return $this->app->make(DatabaseManager::class)->connection($name);
    }
}
