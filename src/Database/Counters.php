<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;

final class Counters
{
    /**
     * @var array<string, int|null>
     */
    private array $baseline;

    public function __construct(private readonly Connection $connection)
    {
        $this->baseline = $this->current();
    }

    public function restore(): void
    {
        foreach ($this->current() as $name => $value) {
            if ($value !== ($this->baseline[$name] ?? null)) {
                $this->reset($name, $this->baseline[$name] ?? null);
            }
        }
    }

    /**
     * @return array<string, int|null>
     */
    private function current(): array
    {
        $counters = [];

        foreach ($this->rows() as $row) {
            $record = (array) $row;
            $name = $record['name'] ?? null;
            $value = $record['value'] ?? null;

            if (is_string($name)) {
                $counters[$name] = is_numeric($value) ? (int) $value : null;
            }
        }

        return $counters;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function rows(): array
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            return $this->connection->select('select sequencename as name, last_value as value from pg_sequences where schemaname = current_schema()');
        }

        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [];
        }

        if ($this->connection->getDriverName() === 'mysql') {
            $this->connection->unprepared('set session information_schema_stats_expiry = 0');
        }

        if ($this->connection->getDriverName() === 'mariadb') {
            return $this->connection->select(<<<'SQL'
                select table_name as name, coalesce(auto_increment, 1) as value
                from information_schema.tables
                where table_schema = database() and table_type = 'BASE TABLE' and auto_increment is not null
                SQL);
        }

        return $this->connection->select(<<<'SQL'
            select t.table_name as name, coalesce(t.auto_increment, 1) as value
            from information_schema.tables t
            join information_schema.columns c on c.table_schema = t.table_schema and c.table_name = t.table_name
            where t.table_schema = database() and t.table_type = 'BASE TABLE' and c.extra like '%auto_increment%'
            SQL);
    }

    private function reset(string $name, ?int $value): void
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->selectOne('select setval(?, ?, ?)', ['"'.str_replace('"', '""', $name).'"', $value ?? 1, $value !== null]);

            return;
        }

        if ($this->connection->transactionLevel() !== 0 || $value === null) {
            return;
        }

        $table = '`'.str_replace('`', '``', $name).'`';
        $pdo = $this->connection->getPdo();

        if ($value === 1 && ! $this->connection->table($name)->exists()) {
            $pdo->exec('set foreign_key_checks = 0');

            try {
                $pdo->exec('truncate table '.$table);
            } finally {
                $pdo->exec('set foreign_key_checks = 1');
            }

            return;
        }

        $pdo->exec('alter table '.$table.' auto_increment = '.$value);
    }
}
