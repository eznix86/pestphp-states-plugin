<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;
use PDO;
use Throwable;

final class Rows
{
    /**
     * @var array<string, list<string>>
     */
    private array $keys = [];

    public function __construct(private readonly Connection $connection) {}

    /**
     * @return list<string>
     */
    public function primaryKey(string $table): array
    {
        return $this->keys($table);
    }

    public function tracked(string $table): bool
    {
        return $this->keys($table) !== [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function read(string $table): array
    {
        $keys = $this->keys($table);
        $rows = [];

        $statement = $this->connection->getPdo()->query('select * from '.$this->wrap($table));

        foreach ($statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC) as $fetched) {
            $row = [];

            foreach (is_array($fetched) ? $fetched : [] as $column => $value) {
                $row[(string) $column] = $value;
            }

            if (array_any($row, fn (mixed $value): bool => is_resource($value))) {
                $this->keys[$table] = [];

                return [];
            }

            $rows[(string) json_encode(array_map(fn (string $key): mixed => $row[$key] ?? null, $keys))] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $before
     * @param  array<string, array<string, mixed>>  $after
     */
    public function diff(string $table, array $before, array $after): Delta
    {
        return new Delta(
            $table,
            array_values(array_filter($before, fn (array $row, string $key): bool => ! isset($after[$key]) || $after[$key] !== $row, ARRAY_FILTER_USE_BOTH)),
            array_values(array_filter($after, fn (array $row, string $key): bool => ! isset($before[$key]) || $before[$key] !== $row, ARRAY_FILTER_USE_BOTH)),
        );
    }

    public function revert(Delta $delta): void
    {
        $this->remove($delta->table, $delta->added);
        $this->add($delta->table, $delta->removed);
    }

    public function reapply(Delta $delta): void
    {
        $this->remove($delta->table, $delta->removed);
        $this->add($delta->table, $delta->added);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function remove(string $table, array $rows): void
    {
        $keys = $this->keys($table);
        $where = implode(' and ', array_map(fn (string $key): string => $this->connection->getQueryGrammar()->wrap($key).' = ?', $keys));

        foreach (array_reverse($rows) as $row) {
            $this->run('delete from '.$this->wrap($table).' where '.$where, array_map(fn (string $key): mixed => $row[$key] ?? null, $keys));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function add(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            $columns = implode(', ', array_map(fn (string $column): string => $this->connection->getQueryGrammar()->wrap($column), array_keys($row)));

            $this->run('insert into '.$this->wrap($table).' ('.$columns.') values ('.implode(', ', array_fill(0, count($row), '?')).')', array_values($row));
        }
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function run(string $sql, array $bindings): void
    {
        $statement = $this->connection->getPdo()->prepare($sql);
        $this->connection->bindValues($statement, $this->connection->prepareBindings($bindings));
        $statement->execute();
    }

    private function wrap(string $table): string
    {
        return $this->connection->getQueryGrammar()->wrap($table);
    }

    /**
     * @return list<string>
     */
    private function keys(string $table): array
    {
        if (isset($this->keys[$table])) {
            return $this->keys[$table];
        }

        try {
            $primary = array_find($this->connection->getSchemaBuilder()->getIndexes($table), fn (array $index): bool => $index['primary'] === true);
        } catch (Throwable) {
            return $this->keys[$table] = [];
        }

        return $this->keys[$table] = $primary['columns'] ?? [];
    }
}
