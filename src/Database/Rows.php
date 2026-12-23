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

            $rows[$this->identity($keys, $row)] = $row;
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
        $this->move($delta->table, $delta->added, $delta->removed);
    }

    public function reapply(Delta $delta): void
    {
        $this->move($delta->table, $delta->removed, $delta->added);
    }

    /**
     * @param  list<array<string, mixed>>  $from
     * @param  list<array<string, mixed>>  $to
     */
    private function move(string $table, array $from, array $to): void
    {
        $keys = $this->keys($table);
        $before = $this->identified($keys, $from);
        $after = $this->identified($keys, $to);

        $this->remove($table, array_diff_key($before, $after));

        foreach (array_intersect_key($after, $before) as $row) { // @pest-mutate-ignore: UnwrapArrayIntersectKey
            $this->update($table, $keys, $row);
        }

        $this->add($table, array_diff_key($after, $before));
    }

    /**
     * @param  list<string>  $keys
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function identified(array $keys, array $rows): array
    {
        $identified = [];

        foreach ($rows as $row) {
            $identified[$this->identity($keys, $row)] = $row;
        }

        return $identified;
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $row
     */
    private function identity(array $keys, array $row): string
    {
        return json_encode(array_map(fn (string $key): mixed => $row[$key] ?? null, $keys), JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $row
     */
    private function update(string $table, array $keys, array $row): void
    {
        $values = array_diff_key($row, array_flip($keys)); // @pest-mutate-ignore: UnwrapArrayDiffKey,UnwrapArrayFlip
        $grammar = $this->connection->getQueryGrammar();
        $set = implode(', ', array_map(fn (string $column): string => $grammar->wrap($column).' = ?', array_keys($values)));
        $where = implode(' and ', array_map(fn (string $key): string => $grammar->wrap($key).' = ?', $keys));

        $this->run('update '.$this->wrap($table).' set '.$set.' where '.$where, [...array_values($values), ...array_map(fn (string $key): mixed => $row[$key] ?? null, $keys)]);
    }

    /**
     * @param  array<array<string, mixed>>  $rows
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
     * @param  array<array<string, mixed>>  $rows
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
