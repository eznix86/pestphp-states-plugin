<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Database\Counters;
use Eznix86\PestStates\Database\Identities;
use Eznix86\PestStates\Database\RealBackend;
use Eznix86\PestStates\Database\RealConnections;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Database\SimulatedBackend;
use Eznix86\PestStates\Database\Tables;
use Eznix86\PestStates\Laravel;
use Eznix86\PestStates\Queue\CapturedQueue;
use Eznix86\PestStates\Queue\JobRunner;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Support\MethodCall;
use Eznix86\PestStates\Support\Mocks;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use LogicException;
use Mockery\Container as Mockery;
use Mockery\MockInterface;
use ReflectionClass;
use ReflectionProperty;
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

    private ?Mockery $mockery = null;

    private Identities $identities;

    private ?CapturedQueue $queue = null;

    private ?Clock $clock = null;

    private bool $listening = false;

    private bool $watching = false;

    private ?Model $model = null;

    private ?object $service = null;

    private Tables $tables;

    private Snapshot $snapshot;

    /**
     * @var array<array-key, mixed>
     */
    private array $instances = [];

    /**
     * @var array<array-key, mixed>
     */
    private array $scoped = [];

    private ?FakeBinder $binder = null;

    private bool $started = false;

    private ?Rewind $rewind = null;

    private readonly Touches $touches;

    public function __construct(private readonly bool $reduceRaces = true)
    {
        $this->touches = new Touches;
    }

    public function start(Spec $spec, Run $run): void
    {
        $this->stop();

        $this->spec = $spec;
        $this->run = $run;
        $this->app = Laravel::app();
        $this->real = $spec->connection === null ? null : new RealConnections($this->app, $spec->connection);

        if ($this->real instanceof RealConnections) {
            $this->connection = $this->real->main();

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
        $this->mockery = Mocks::container();
        $this->instances = $this->containerInstances();

        $binder = $this->binder = new FakeBinder($run);
        $this->bindFakes($spec, $binder);
        $this->bindQueue($spec);
        $this->clock = $spec->times === [] && ! $spec->queue ? null : new Clock;
        $this->share($spec);
        $this->scoped = $this->containerInstances();
        $this->rewind = new Rewind((new SharedState($this->scoped))->tracked());
        $subject = $spec->subject;

        if ($subject instanceof Factory) {
            $this->model = $this->create($subject);
        } elseif (is_object($subject)) {
            $this->service = Clones::of($subject);
        } else {
            $this->service = $this->build($spec, $binder);
        }

        $this->tables = Tables::of($this->connection, $this->model, $spec->watching, $spec->ignoring, $this->identities);
    }

    public function call(Step $step): void
    {
        $this->clock?->apply($step);
        $scope = new Scope($this->app, $this->scoped, new SharedState($this->scoped, $this->touches));
        $requests = array_map(fn (int $id): Closure => $this->request($step, $scope, $id), range(1, $step->times));

        if ($step->times === 1 && ! $this->spec->mayCrash) {
            $requests[0]();

            return;
        }

        $backend = $this->real instanceof RealConnections ? new RealBackend($this->real) : new SimulatedBackend($this->connection);
        $failures = (new Scheduler($this->connection, $this->run, $step, $this->spec->mayCrash, $backend, $scope, $this->reduceRaces && ! $this->spec->queue))->run($requests);
        $this->queue?->dropDeferred();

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
        return $this->model instanceof Model ? $this->fresh($this->model) : $this->service();
    }

    public function copy(): object
    {
        return $this->model instanceof Model ? $this->fresh($this->model) : Clones::of($this->service());
    }

    public function jobs(): array
    {
        return $this->queue?->pending() ?? [];
    }

    public function fingerprint(): string
    {
        $tables = $this->tables->fingerprint();
        $subject = $this->model instanceof Model ? '' : $this->snapshot->fingerprint($this->service());
        $queue = $this->queue instanceof CapturedQueue ? $this->snapshot->fingerprint((object) ['jobs' => $this->queue->jobs()]) : '';

        return md5($tables.$subject.$queue.($this->clock?->fingerprint() ?? ''));
    }

    public function snapshot(): array
    {
        $own = $this->model instanceof Model ? array_map($this->snapshot->short(...), $this->tables->attributes($this->fresh($this->model))) : $this->snapshot->display($this->service());

        $queue = $this->queue instanceof CapturedQueue ? ['queue' => '['.implode(', ', array_map(fn (array $job): string => preg_replace('/^job /', '', $job['label']) ?? $job['label'], $this->queue->pending())).']'] : [];

        return $own + $queue + $this->tables->cells($this->snapshot, $this->model?->getTable());
    }

    public function stop(): void
    {
        if ($this->started) {
            $this->started = false;
            $this->finishDatabase();
        }

        if ($this->instances !== []) {
            (new ReflectionProperty(Container::class, 'instances'))->setValue($this->app, $this->instances);
            $this->instances = [];
        }

        if ($this->queue instanceof CapturedQueue) {
            $this->queue = null;
            Facade::clearResolvedInstance('queue');
        }

        $this->rewind?->restore();
        $this->rewind = null;
        $this->clock?->restore();
        $this->clock = null;
        $this->model = null;
        $this->service = null;
        $this->binder = null;
        $this->scoped = [];
        $this->mockery?->mockery_close();
        $this->mockery = null;
    }

    private function finishDatabase(): void
    {
        if ($this->real instanceof RealConnections) {
            try {
                $this->real->reseed($this->reseeded($this->spec));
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
    private function reseeded(Spec $spec): array
    {
        $model = $spec->subject instanceof Factory ? $spec->subject->modelName() : null;

        return Tables::of($this->connection, $model === null ? null : new $model, $spec->watching, $spec->ignoring, new Identities($this->connection))->names;
    }

    private function bindQueue(Spec $spec): void
    {
        if (! $spec->queue) {
            return;
        }

        $this->queue = new CapturedQueue(fn (): int => $this->connection->transactionLevel(), $this->connection->transactionLevel());
        $this->app->instance('queue', $this->queue);
        $this->listenForCommits();
        Facade::clearResolvedInstance('queue');
    }

    private function share(Spec $spec): void
    {
        if (! array_any($spec->calls, fn (CallSpec $call): bool => $call->concurrent > 1)) {
            return;
        }

        $this->app->loadDeferredProviders();

        foreach (['cache', 'session'] as $abstract) {
            if ($this->app->bound($abstract)) {
                $this->app->make($abstract);
            }
        }

        if (! $this->watching) {
            $this->watching = true;
            $this->app->make(Dispatcher::class)->listen('Illuminate\\Cache\\Events\\*', fn (): int => $this->touches->count++);
        }
    }

    private function listenForCommits(): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($event->connection === $this->connection) {
                $this->queue?->committed($this->connection->transactionLevel());
            }
        });
        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($event->connection === $this->connection) {
                $this->queue?->rolledBack($this->connection->transactionLevel());
            }
        });
    }

    private function request(Step $step, Scope $scope, int $id): Closure
    {
        if ($step->job !== null) {
            $queue = $this->queue ?? throw new LogicException('withQueue() is not on, so there is no job to run.');
            $entry = $queue->take($step->job, $step->position);
            $this->clock?->advance($entry->due, $step);
            $runner = new JobRunner($this->app, $queue);

            return function () use ($runner, $entry, $step): void {
                $runner->run($entry, $step);
            };
        }

        $target = $this->targetOf($step, $scope, $id);

        return fn (): mixed => MethodCall::invoke($target, $step->method, $step->arguments);
    }

    private function targetOf(Step $step, Scope $scope, int $id): object
    {
        if ($this->model instanceof Model) {
            return $this->fresh($this->model);
        }

        return $step->times === 1 ? $this->service() : $scope->within($id, fn (): object => $this->rebuilt());
    }

    private function rebuilt(): object
    {
        $subject = $this->spec->subject;

        if (is_object($subject)) {
            return Clones::of($subject);
        }

        return $this->build($this->spec, $this->binder ?? throw new LogicException('The store was not started.'));
    }

    private function service(): object
    {
        return $this->service ?? throw new InvalidArgumentException('The store was not started.');
    }

    private function fresh(Model $model): Model
    {
        return $model->fresh() ?? $model;
    }

    /**
     * @param  Factory<Model>  $factory
     */
    private function create(Factory $factory): Model
    {
        $model = $factory->create();

        return $model instanceof Model ? $model : throw new LogicException('The factory must create one model. Remove count() from it.');
    }

    private function connectionFor(Spec $spec): Connection
    {
        $model = $spec->subject instanceof Factory ? $spec->subject->modelName() : null;
        $name = $model === null ? null : (new $model)->getConnectionName();

        return $this->app->make(DatabaseManager::class)->connection($name);
    }

    private function bindFakes(Spec $spec, FakeBinder $binder): void
    {
        foreach ($spec->fakes as $fake) {
            $mock = $this->mockery?->mock($fake->class);
            assert($mock instanceof MockInterface);
            $binder->bind($mock, $fake->class, $fake->methods);
            $this->app->instance($fake->class, $mock);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function containerInstances(): array
    {
        $instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($this->app);

        return is_array($instances) ? $instances : [];
    }

    private function resolve(string $type): ?object
    {
        if (! $this->app->bound($type) && (! class_exists($type) || ! (new ReflectionClass($type))->isInstantiable())) {
            return null;
        }

        $service = $this->app->make($type);

        return is_object($service) ? $service : null;
    }

    private function build(Spec $spec, FakeBinder $binder): object
    {
        $class = $spec->subject;
        assert(is_string($class));

        if (! class_exists($class)) {
            throw new InvalidArgumentException(sprintf('Class [%s] does not exist.', $class));
        }

        if ($spec->helpers === []) {
            return $this->app->make($class, $this->named($class, $spec->constructorArgs));
        }

        $autowire = new Autowire($this->resolve(...));
        $mock = $this->mockery?->mock($class, $autowire->arguments($class, $spec->constructorArgs));
        assert($mock instanceof MockInterface);
        $mock->makePartial()->shouldAllowMockingProtectedMethods();
        $binder->bind($mock, $class, $spec->helpers);

        return $mock;
    }

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $given
     * @return array<string, mixed>
     */
    private function named(string $class, array $given): array
    {
        $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
        $named = [];

        foreach ($given as $key => $value) {
            $name = is_int($key) ? ($parameters[$key] ?? null)?->getName() : $key;

            if ($name === null) {
                throw new InvalidArgumentException(sprintf('[%s] has no constructor parameter at position %d.', $class, $key));
            }

            $named[$name] = $value;
        }

        return $named;
    }
}
