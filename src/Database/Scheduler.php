<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Eznix86\PestStates\Result\Query;
use Eznix86\PestStates\Result\QueryType;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Fiber;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;
use Throwable;
use WeakMap;

final class Scheduler
{
    private static ?self $current = null;

    /**
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $attached = null;

    /**
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $listening = null;

    /**
     * @var array<int, Fiber<mixed, mixed, mixed, mixed>>
     */
    private array $fibers = [];

    /**
     * @var array<int, int>
     */
    private array $ids = [];

    /**
     * @var array<int, Statement>
     */
    private array $pending = [];

    /**
     * @var array<int, Throwable>
     */
    private array $failures = [];

    /**
     * @var array<int, list<int>>
     */
    private array $marks = [];

    /**
     * @var array<int, true>
     */
    private array $waiting = [];

    /**
     * @var array<int, true>
     */
    private array $stalled = [];

    private readonly Locks $locks;

    private readonly ?Simulation $simulation;

    /**
     * @var array<int, true>
     */
    private array $dirty = [];

    /**
     * @var array<int, true>
     */
    private array $implicit = [];

    private bool $visible = false;

    /**
     * @var array{fiber: int, footprints: array<int, Footprint>, changed: bool}|null
     */
    private ?array $previous = null;

    /**
     * @param  (Closure(): void)|null  $atCommit
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Run $run,
        private readonly Step $step,
        private readonly bool $mayCrash,
        private readonly Backend $backend,
        private readonly Isolation $isolation,
        private readonly ?Closure $atCommit = null,
    ) {
        $this->locks = new Locks;
        $this->simulation = $backend instanceof Simulation ? $backend : null;
    }

    /**
     * @param  list<Closure(): mixed>  $requests
     * @return array<int, Throwable>
     */
    public function run(array $requests): array
    {
        $this->backend->start($this, count($requests));
        self::listen($this->connection);
        self::$current = $this;

        try {
            foreach ($requests as $index => $request) {
                $this->launch($index + 1, $request);
            }

            $this->schedule();
        } finally {
            self::$current = null;
            $this->isolation->leave();
            $this->backend->finish();
        }

        return $this->failures;
    }

    public static function attach(Connection $connection): void
    {
        self::$attached ??= new WeakMap;

        if (isset(self::$attached[$connection])) {
            return;
        }

        self::$attached[$connection] = true;

        $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $executing): void {
            self::$current?->intercept($sql, $bindings, $executing);
        });
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    public function intercept(string $sql, array $bindings, Connection $connection): void
    {
        $id = $this->currentId();

        if ($id === null || ! $this->backend->owns($connection)) {
            return;
        }

        $this->pending[$id] = Statement::parse($sql, $bindings);
        Fiber::suspend();
    }

    public function executedOn(Connection $connection): void
    {
        if ($this->backend->owns($connection)) {
            $this->simulation?->executed();
        }
    }

    public function stall(): void
    {
        $id = $this->currentId() ?? throw new LogicException('A blocked statement must come from a request.');
        $this->stalled[$id] = true;
        Fiber::suspend();
    }

    public function deadlocked(string $sql): void
    {
        $id = $this->currentId();

        if ($id !== null) {
            $this->step->queries[] = new Query($id, QueryType::Blocked, $sql);
        }
    }

    private static function listen(Connection $connection): void
    {
        $events = $connection->getEventDispatcher() ?? throw new LogicException('The database connection has no event dispatcher.');

        self::$listening ??= new WeakMap; // @pest-mutate-ignore: CoalesceEqualToEqual

        if (isset(self::$listening[$events])) {
            return;
        }

        self::$listening[$events] = true;

        $events->listen(QueryExecuted::class, static fn (QueryExecuted $event) => self::$current?->executedOn($event->connection));
        $events->listen(TransactionBeginning::class, static fn (TransactionBeginning $event) => self::$current?->transaction('begin', $event->connection));
        $events->listen(TransactionCommitted::class, static fn (TransactionCommitted $event) => self::$current?->transaction('commit', $event->connection));
        $events->listen(TransactionRolledBack::class, static fn (TransactionRolledBack $event) => self::$current?->transaction('rollback', $event->connection));
    }

    /**
     * @param  Closure(): mixed  $request
     */
    private function launch(int $id, Closure $request): void
    {
        $fiber = new Fiber(function () use ($id, $request): void {
            try {
                $request();
            } catch (Throwable $e) {
                $this->failures[$id] = $e;
            }
        });

        $this->fibers[$id] = $fiber;
        $this->ids[spl_object_id($fiber)] = $id;
        $this->backend->enter($id);
        $this->isolation->enter($id);
        $before = $this->depth($id);
        $fiber->start();
        $this->reconcile($id, $before);
        $this->settle($id);
    }

    private function schedule(): void
    {
        while (($live = $this->live()) !== []) {
            $this->queueArrivals($live);
            $runnable = $this->runnable($live);

            if ($runnable === []) {
                $this->deadlock($live);
            }

            $covered = $this->covered($runnable);
            $allowed = [...array_values(array_diff($runnable, $covered)), ...$covered];
            $options = $this->mayCrash ? [...$allowed, ...array_map(fn (int $id): int => -$id, $runnable)] : $allowed;

            $event = $this->run->schedule($options);
            $preceding = $this->previous;
            $this->previous = $this->run->reduces() && $event > 0 ? ['fiber' => $event, 'footprints' => $this->footprints($runnable), 'changed' => false] : null; // @pest-mutate-ignore: FalseToTrue

            if ($event < 0) {
                $this->crash(-$event);

                continue;
            }

            $resumed = $this->resume($event);
            $this->publish();

            if ($resumed && in_array($event, $covered, true) && self::quiet($preceding) && self::quiet($this->previous)) {
                throw new Pruned('Another order of the same queries covers this one.');
            }
        }
    }

    private function publish(): void
    {
        if (! $this->visible) {
            return;
        }

        $this->visible = false;
        $this->isolation->leave();
        $this->backend->committed($this->atCommit ?? throw new LogicException('A commit was seen without a rule to check.'));
    }

    /**
     * @param  array{fiber: int, footprints: array<int, Footprint>, changed: bool}|null  $transition
     */
    private static function quiet(?array $transition): bool
    {
        return $transition !== null && ! $transition['changed'];
    }

    /**
     * @param  list<int>  $runnable
     * @return list<int>
     */
    private function covered(array $runnable): array
    {
        $previous = $this->previous;

        if ($previous === null || ! self::quiet($previous)) { // @pest-mutate-ignore: BooleanOrToBooleanAnd
            return [];
        }

        return array_values(array_filter($runnable, fn (int $id): bool => $id < $previous['fiber']
            && isset($previous['footprints'][$id])
            && $previous['footprints'][$id]->commutesWith($previous['footprints'][$previous['fiber']])));
    }

    /**
     * @param  list<int>  $runnable
     * @return array<int, Footprint>
     */
    private function footprints(array $runnable): array
    {
        $footprints = [];

        foreach ($runnable as $id) {
            $footprints[$id] = $this->simulation?->footprint($id, $this->pending[$id]) ?? Footprint::unknown();
        }

        return $footprints;
    }

    /**
     * @param  list<int>  $live
     * @return list<int>
     */
    private function runnable(array $live): array
    {
        $free = array_values(array_filter($live, fn (int $id): bool => ! isset($this->waiting[$id])));
        $runnable = array_values(array_filter($free, fn (int $id): bool => ! $this->blocked($id)));

        return $runnable === [] && $this->backend->probes() ? $free : $runnable;
    }

    /**
     * @return list<int>
     */
    private function live(): array
    {
        return array_values(array_filter(array_keys($this->fibers), fn (int $id): bool => isset($this->pending[$id])));
    }

    private function blocked(int $id): bool
    {
        $lock = $this->pending[$id]->lock();

        return $lock instanceof Lock && $this->locks->blocks($id, $lock);
    }

    /**
     * @param  list<int>  $live
     */
    private function queueArrivals(array $live): void
    {
        if (! $this->simulation instanceof Simulation) {
            return;
        }

        $arriving = [];

        foreach ($live as $id) {
            $lock = $this->pending[$id]->lock();

            if (! isset($this->waiting[$id]) && $lock instanceof Lock && ! $this->locks->waits($id) && $this->locks->blocks($id, $lock)) {
                $arriving[$id] = $lock;
            }
        }

        while ($arriving !== []) {
            $ids = array_keys($arriving);
            $id = $ids[count($ids) > 1 ? $this->run->chooseIndex('queue', count($ids)) : 0]; // @pest-mutate-ignore: GreaterToGreaterOrEqual,DecrementInteger
            $this->locks->wait($id, $arriving[$id]);
            unset($arriving[$id]);
        }
    }

    private function resume(int $id): bool
    {
        $statement = $this->pending[$id];
        unset($this->pending[$id], $this->stalled[$id]);

        $lock = $statement->lock();
        $holding = $lock instanceof Lock && ($this->marks[$id] ?? []) !== [];

        if ($holding) {
            $this->locks->hold($id, $lock);
        } elseif ($lock instanceof Lock) {
            $this->locks->forget($id, $lock);
        }

        $transactional = ($this->marks[$id] ?? []) !== [] && ! isset($this->implicit[$id]);
        $wasDirty = isset($this->dirty[$id]);
        $writes = $this->atCommit instanceof Closure && $statement->type->mutates();

        if ($writes && $transactional) {
            $this->dirty[$id] = true;
        }

        $logged = count($this->step->queries);
        $this->step->queries[] = new Query($id, $statement->type, $this->display($statement), $statement->table, $statement->locking());
        $this->backend->enter($id);
        $this->isolation->enter($id);
        $resume = fn () => $this->fibers[$id]->resume();
        $watching = $this->previous !== null;
        $before = $watching ? $this->isolation->shared() : '';
        $depth = $this->depth($id);

        if ($this->simulation instanceof Simulation) {
            $this->simulation->execute($id, $statement, ($this->marks[$id] ?? []) !== [], $resume);
        } else {
            $resume();
        }

        if (isset($this->stalled[$id])) {
            $this->pending[$id] = $statement;
            $this->waiting[$id] = true;
            $this->step->queries = array_slice($this->step->queries, 0, $logged);

            if (! $wasDirty) {
                unset($this->dirty[$id]);
            }

            if ($holding) {
                $this->locks->forget($id, $lock);
            }

            return false; // @pest-mutate-ignore: FalseToTrue
        }

        if ($this->previous !== null) {
            $this->previous['changed'] = $this->isolation->shared() !== $before;
        }

        $this->reconcile($id, $depth);
        $this->commitImplicitly($id, $statement);
        $this->visible = $this->visible || ($writes && ! $transactional);

        $this->settle($id);

        return true;
    }

    /**
     * @return array{int, int}
     */
    private function depth(int $id): array
    {
        return [$this->backend->level($id), count($this->marks[$id] ?? [])];
    }

    /**
     * @param  array{int, int}  $before
     */
    private function reconcile(int $id, array $before): void
    {
        [$level, $length] = $before;
        $expected = max(0, $length + $this->backend->level($id) - $level);

        if (count($this->marks[$id] ?? []) <= $expected) {
            return;
        }

        $this->marks[$id] = array_slice($this->marks[$id], 0, $expected);

        if ($expected > 0) {
            return;
        }

        if (isset($this->dirty[$id])) {
            $this->simulation?->commit($id);
            $this->visible = $this->visible || $this->atCommit instanceof Closure;
            $this->step->queries[] = new Query($id, QueryType::Commit);
        }

        unset($this->dirty[$id], $this->implicit[$id]);
        $this->release($id);
    }

    private function commitImplicitly(int $id, Statement $statement): void
    {
        if (! $this->atCommit instanceof Closure || ! $statement->commitsImplicitly() || ! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->visible = true;
        unset($this->dirty[$id]);

        if (($this->marks[$id] ?? []) !== []) {
            $this->implicit[$id] = true;
        }
    }

    private function crash(int $id): void
    {
        $statement = $this->pending[$id];
        unset($this->pending[$id]);

        unset($this->dirty[$id], $this->implicit[$id]);
        $this->step->crashed = true;
        $this->step->queries[] = new Query($id, QueryType::Crash, $this->display($statement), $statement->table);

        $this->backend->abort($id, ($this->marks[$id] ?? [])[0] ?? null);
        $this->marks[$id] = [];
        $this->release($id);
    }

    /**
     * @param  list<int>  $live
     */
    private function deadlock(array $live): never
    {
        foreach ($live as $id) {
            $this->step->queries[] = new Query($id, QueryType::Blocked, $this->display($this->pending[$id]), $this->pending[$id]->table);
        }

        throw new Deadlock('No request can continue: each one waits for a row another one holds.');
    }

    private function settle(int $id): void
    {
        if (! $this->fibers[$id]->isTerminated()) {
            return;
        }

        $this->marks[$id] = [];
        unset($this->dirty[$id], $this->implicit[$id]);
        $this->release($id);
    }

    private function release(int $id): void
    {
        $this->locks->release($id);
        $this->waiting = [];
    }

    private function currentId(): ?int
    {
        $fiber = Fiber::getCurrent();

        return $fiber instanceof Fiber ? ($this->ids[spl_object_id($fiber)] ?? null) : null;
    }

    private function transaction(string $kind, Connection $connection): void
    {
        $id = $this->currentId();

        if ($id === null || ! $this->backend->owns($connection)) {
            return;
        }

        $closed = ($this->marks[$id] ?? []) === [];

        if ($kind === 'begin') {
            $this->marks[$id][] = $this->simulation?->mark() ?? 0; // @pest-mutate-ignore: DecrementInteger,IncrementInteger
            if ($closed) {
                $this->step->queries[] = new Query($id, QueryType::Begin);
            }

            return;
        }

        if ($closed) {
            return;
        }

        $mark = array_pop($this->marks[$id]);

        if ($kind === 'rollback') {
            $this->simulation?->undo($id, $mark);
        }

        if ($this->marks[$id] === []) {
            if ($kind === 'commit') {
                $this->simulation?->commit($id);
                $this->visible = $this->visible || isset($this->dirty[$id]);
            }

            unset($this->dirty[$id], $this->implicit[$id]);

            $this->release($id);
            $this->step->queries[] = new Query($id, $kind === 'commit' ? QueryType::Commit : QueryType::Rollback);
        }
    }

    private function display(Statement $statement): string
    {
        $sql = $this->connection->getQueryGrammar()->substituteBindingsIntoRawSql($statement->sql, $this->connection->prepareBindings($statement->bindings));
        $sql = (string) preg_replace('#\s*/\*(for (?:update|share))\*/#', ' $1', $sql);
        $sql = (string) preg_replace('/\s+returning "?id"?$/i', '', $sql);

        return str_replace(['"', '`'], '', $sql);
    }
}
