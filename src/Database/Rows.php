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

    /**
     * @var array<string, string>
     */
    private array $reasons = [];

    public function __construct(private readonly Connection $connection) {}

    /**
     * @return list<string>
     */
    public function primaryKey(string $table): array
    {
        return $this->keys($table);
    }

    public function untrackable(string $table): ?string
    {
        $reason = $this->reasons[$table] ??= $this->reason($table);

        return $reason === '' ? null : $reason;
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

    private function reason(string $table): string
    {
        if ($this->keys($table) === []) {
            return 'has no primary key';
        }

        return array_any($this->types($table), fn (string $type): bool => preg_match('/blob|bytea|binary/i', $type) === 1) ? 'has a binary column' : '';
    }

    /**
     * @return list<string>
     */
    private function types(string $table): array
    {
        try {
            return array_map(fn (array $column): string => $column['type_name'], $this->connection->getSchemaBuilder()->getColumns($table));
        } catch (Throwable) {
            return [];
        }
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
