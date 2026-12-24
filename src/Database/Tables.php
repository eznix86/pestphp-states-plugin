<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Eznix86\PestStates\Store\Snapshot;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

final class Tables
{
    /**
     * @param  list<string>  $names
     * @param  list<string>  $ignoring
     */
    public function __construct(
        private readonly Connection $connection,
        public readonly array $names,
        private readonly array $ignoring,
        private readonly Identities $identities,
    ) {}

    /**
     * @param  list<string>  $watching
     * @param  list<string>  $ignoring
     */
    public static function of(Connection $connection, ?Model $model, array $watching, array $ignoring, Identities $identities): self
    {
        $names = $model instanceof Model ? [$model->getTable()] : [];

        foreach ($watching as $entry) {
            $names[] = is_a($entry, Model::class, true) ? (new $entry)->getTable() : $entry;
        }

        $columns = ['created_at', 'updated_at', ...$ignoring];

        if ($model instanceof Model) {
            array_push($columns, ...self::timestamps($model));
        }

        foreach ($watching as $entry) {
            if (is_a($entry, Model::class, true)) {
                $related = new $entry;
                array_push($columns, ...self::timestamps($related));
            }
        }

        return new self($connection, array_values(array_unique($names)), array_values(array_unique($columns)), $identities);
    }

    /**
     * @return list<string>
     */
    private static function timestamps(Model $model): array
    {
        return array_values(array_filter([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()], fn (?string $column): bool => $column !== null && $column !== ''));
    }

    public function fingerprint(): string
    {
        return md5(serialize(array_map($this->rows(...), $this->records())));
    }

    /**
     * @var array<string, true>|null
     */
    private ?array $known = null;

    /**
     * @return array<string, string>
     */
    public function cells(Snapshot $snapshot, ?string $skip): array
    {
        $cells = [];
        $seen = [];
        $all = $this->records();

        foreach ($this->names as $table) {
            if ($table === $skip) {
                continue;
            }

            $records = $all[$table];
            $cells[$table] = (string) count($records);

            foreach ($records as $index => $record) {
                $id = $record['id'] ?? null;
                $row = $table.'#'.(is_int($id) || is_string($id) ? $id : $index + 1);
                $seen[$row] = true;

                if ($this->known !== null && ! isset($this->known[$row])) {
                    continue;
                }

                foreach ($record as $column => $value) {
                    $cells[$row.'.'.$column] = $snapshot->short($value);
                }
            }
        }

        $this->known ??= $seen;

        return $cells;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function raw(string $table): array
    {
        return array_values(array_map($this->columns(...), $this->connection->table($table)->get()->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(Model $model): array
    {
        return $this->identities->normalise($model->getTable(), array_diff_key($model->getAttributes(), array_flip($this->ignoring)));
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function records(): array
    {
        $raw = [];

        foreach ($this->names as $table) {
            $raw[$table] = array_values(array_map($this->columns(...), $this->connection->table($table)->get()->all()));
            $this->identities->observe($table, $raw[$table]);
        }

        $records = [];

        foreach ($raw as $table => $rows) {
            $records[$table] = array_map(
                fn (array $row): array => $this->identities->normalise($table, array_diff_key($row, array_flip($this->ignoring))),
                $rows,
            );
        }

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private function columns(object $row): array
    {
        $columns = [];

        foreach (get_object_vars($row) as $column => $value) {
            $columns[(string) $column] = $value;
        }

        return $columns;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<string>
     */
    private function rows(array $records): array
    {
        $rows = array_map(fn (array $record): string => json_encode($record, JSON_THROW_ON_ERROR), $records);
        sort($rows);

        return $rows;
    }
}
