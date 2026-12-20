<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use WeakMap;

final class Identities
{
    /**
     * @var WeakMap<Connection, array<string, array{key: string|null, references: array<string, string>}>>|null
     */
    private static ?WeakMap $schemas = null;

    /**
     * @var array<string, array<int|string, int>>
     */
    private array $seen = [];

    public function __construct(private readonly Connection $connection) {}

    /**
     * @param  list<array<string, mixed>>  $records
     */
    public function observe(string $table, array $records): void
    {
        $key = $this->schema($table)['key'];

        if ($key === null) {
            return;
        }

        $ids = array_filter(array_column($records, $key), fn (mixed $id): bool => is_int($id) || is_string($id));
        sort($ids);

        foreach ($ids as $id) {
            $this->ordinal($table, $id);
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function normalise(string $table, array $record): array
    {
        $schema = $this->schema($table);

        foreach ($record as $column => $value) {
            $target = $column === $schema['key'] ? $table : ($schema['references'][$column] ?? null);

            if ($target !== null && (is_int($value) || is_string($value))) {
                $record[$column] = $this->ordinal($target, $value);
            }
        }

        return $record;
    }

    public function identify(string $table, mixed $id): mixed
    {
        return is_int($id) || is_string($id) ? $this->ordinal($table, $id) : $id;
    }

    public function named(string $property, mixed $value): mixed
    {
        $column = Str::snake($property);

        if (! str_ends_with($column, '_id') || ! is_int($value) && ! is_string($value)) {
            return $value;
        }

        $table = Str::plural(Str::beforeLast($column, '_id'));

        return $this->parent($table) ? $this->ordinal($table, $value) : $value;
    }

    private function parent(string $table): bool
    {
        return $this->connection->getSchemaBuilder()->hasTable($table) && $this->key($table) === 'id';
    }

    private function ordinal(string $table, int|string $id): int
    {
        return $this->seen[$table][$id] ??= count($this->seen[$table] ?? []) + 1;
    }

    /**
     * @return array{key: string|null, references: array<string, string>}
     */
    private function schema(string $table): array
    {
        self::$schemas ??= new WeakMap;
        $known = self::$schemas[$this->connection] ?? [];

        if (! isset($known[$table])) {
            $known[$table] = ['key' => $this->key($table), 'references' => $this->references($table)];
            self::$schemas[$this->connection] = $known;
        }

        return $known[$table];
    }

    private function key(string $table): ?string
    {
        foreach ($this->connection->getSchemaBuilder()->getColumns($table) as $column) {
            if ($column['auto_increment']) {
                return $column['name'];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function references(string $table): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $references = [];

        foreach ($schema->getForeignKeys($table) as $foreign) {
            if (count($foreign['columns']) === 1 && $this->key($foreign['foreign_table']) === $foreign['foreign_columns'][0]) {
                $references[$foreign['columns'][0]] = $foreign['foreign_table'];
            }
        }

        foreach ($schema->getColumns($table) as $column) {
            $parent = Str::plural(Str::beforeLast($column['name'], '_id'));

            if (! isset($references[$column['name']]) && str_ends_with($column['name'], '_id') && $parent !== $table && $schema->hasTable($parent) && $this->key($parent) === 'id') {
                $references[$column['name']] = $parent;
            }
        }

        return $references;
    }
}
