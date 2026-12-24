<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class State
{
    /**
     * @var array<class-string<Model>, list<Model>>
     */
    private array $models = [];

    /**
     * @param  list<string>  $tables
     * @param  Closure(string): list<array<string, mixed>>  $rows
     * @param  (Closure(): list<array{class: string, position: int, label: string}>)|null  $queue
     * @param  (Closure(): Carbon)|null  $now
     */
    public function __construct(
        private readonly array $tables,
        private readonly Closure $rows,
        private readonly ?Calls $calls = null,
        private readonly ?Closure $queue = null,
        private readonly ?Closure $now = null,
    ) {}

    /**
     * @param  list<string>  $tables
     * @param  Closure(string): list<array<string, mixed>>  $rows
     * @param  (Closure(): list<array{class: string, position: int, label: string}>)|null  $queue
     * @param  (Closure(): Carbon)|null  $now
     */
    public static function frozen(array $tables, Closure $rows, ?Calls $calls = null, ?Closure $queue = null, ?Closure $now = null): self
    {
        $loaded = [];

        foreach ($tables as $table) {
            $loaded[$table] = $rows($table);
        }

        $jobs = $queue instanceof Closure ? $queue() : null;
        $moment = $now instanceof Closure ? $now() : null;

        return new self(
            $tables,
            fn (string $table): array => $loaded[$table],
            $calls?->freeze(),
            $jobs === null ? null : fn (): array => $jobs,
            $moment === null ? null : $moment->copy(...),
        );
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T|null
     */
    public function row(string $model, int|string $id): ?Model
    {
        $key = (new $model)->getKeyName();

        return array_find($this->load($model), function (Model $row) use ($key, $id): bool {
            $value = $row->getAttribute($key);

            return (is_int($value) || is_string($value)) && (string) $value === (string) $id;
        });
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return Collection<int, T>
     */
    public function rows(string $model): Collection
    {
        return new Collection($this->load($model));
    }

    /**
     * @param  class-string  $class
     */
    public function calls(string $class, string $method, mixed ...$filter): int
    {
        return ($this->calls ?? throw new LogicException('The state has no fake call history.'))->count($class, $method, $filter);
    }

    /**
     * @return list<array{class: string, position: int, label: string}>
     */
    public function queue(): array
    {
        return ($this->queue ?? throw new LogicException('withQueue() is not on, so the state has no jobs.'))();
    }

    public function now(): Carbon
    {
        return ($this->now ?? throw new LogicException('atTimes() or withQueue() is not on, so the state has no explored clock.'))();
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return list<T>
     */
    private function load(string $model): array
    {
        if (isset($this->models[$model])) {
            return array_values(array_filter($this->models[$model], fn (Model $row): bool => $row instanceof $model)); // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayValues, InstanceOfToTrue
        }

        $prototype = new $model;
        $table = $prototype->getTable();

        if (! in_array($table, $this->tables, true)) {
            throw new LogicException(sprintf('[%s] is not watched, so the state has no rows for it. Add watching(%s::class).', $model, $model));
        }

        $loaded = array_map(function (array $attributes) use ($prototype) {
            $row = $prototype->newFromBuilder($attributes);
            $row->preventsLazyLoading = true;

            return $row;
        }, ($this->rows)($table));
        $this->models[$model] = $loaded;

        return $loaded;
    }
}
