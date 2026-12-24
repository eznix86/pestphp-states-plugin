<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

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
     */
    public function __construct(private readonly array $tables, private readonly Closure $rows) {}

    /**
     * @param  list<string>  $tables
     * @param  Closure(string): list<array<string, mixed>>  $rows
     */
    public static function frozen(array $tables, Closure $rows): self
    {
        $loaded = [];

        foreach ($tables as $table) {
            $loaded[$table] = $rows($table);
        }

        return new self($tables, fn (string $table): array => $loaded[$table]);
    }

    /**
     * @param  class-string<Model>  $model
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
     * @param  class-string<Model>  $model
     * @return Collection<int, Model>
     */
    public function rows(string $model): Collection
    {
        return new Collection($this->load($model));
    }

    /**
     * @param  class-string<Model>  $model
     * @return list<Model>
     */
    private function load(string $model): array
    {
        if (isset($this->models[$model])) {
            return $this->models[$model];
        }

        $prototype = new $model;
        $table = $prototype->getTable();

        if (! in_array($table, $this->tables, true)) {
            throw new LogicException(sprintf('[%s] is not watched, so the state has no rows for it. Add watching(%s::class).', $model, $model));
        }

        return $this->models[$model] = array_map(function (array $attributes) use ($prototype): Model {
            $row = $prototype->newFromBuilder($attributes);
            $row->preventsLazyLoading = true;

            return $row;
        }, ($this->rows)($table));
    }
}
