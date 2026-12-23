<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Eznix86\PestStates\Result\QueryType;

final readonly class Statement
{
    private const string NAME = '((?:[`"\[]?\w+[`"\]]?\.)*[`"\[]?\w+[`"\]]?)';

    /**
     * @param  list<mixed>  $bindings
     */
    private function __construct(
        public string $sql,
        public array $bindings,
        public QueryType $type,
        public ?string $table,
        public ?bool $exclusiveLock,
        public string $rows,
    ) {}

    /**
     * @param  array<mixed>  $bindings
     */
    public static function parse(string $sql, array $bindings): self
    {
        $type = QueryType::of($sql);
        $table = self::table($type, $sql);
        $lock = match (true) {
            $type === QueryType::Select && preg_match('/for (?:no key )?update|\/\*for update\*\//i', $sql) === 1 => true,
            $type === QueryType::Select && preg_match('/lock in share mode|for (?:key )?share|\/\*for share\*\//i', $sql) === 1 => false,
            in_array($type, [QueryType::Update, QueryType::Delete], true) => true,
            default => null,
        };

        return new self($sql, array_values($bindings), $type, $table, $lock, self::rows($sql, array_values($bindings)));
    }

    public function lock(): ?Lock
    {
        return $this->table === null || $this->exclusiveLock === null ? null : new Lock($this->table, $this->rows, $this->exclusiveLock);
    }

    public function reducible(): bool
    {
        $joins = preg_match_all('/\b(?:from|join|union)\b|\(\s*select\b/i', $this->sql);

        return $this->table !== null && match ($this->type) {
            QueryType::Select => $joins === 1,
            QueryType::Update, QueryType::Insert => $joins === 0 && ! str_contains(strtolower($this->sql), 'select'),
            default => false,
        };
    }

    public function keyedBy(string $column): bool
    {
        $parts = preg_split('/\swhere\s/i', $this->sql, 2);
        $where = is_array($parts) ? ($parts[1] ?? null) : null;

        if ($where === null || preg_match('/\bset\b.*?(?<!\w)[`"\[]?'.preg_quote($column, '/').'[`"\]]?\s*=/is', $parts[0]) === 1) {
            return false;
        }

        do {
            $before = $where;
            $where = (string) preg_replace('/\s+(?:limit\s+\d+|for\s+(?:no\s+key\s+)?update|for\s+(?:key\s+)?share|lock\s+in\s+share\s+mode|returning\s+.+|\/\*for\s+(?:update|share)\*\/)\s*$/i', '', $where);
        } while ($where !== $before);

        return preg_match('/^\(?\s*(?:[`"\[]?\w+[`"\]]?\.)*[`"\[]?'.preg_quote($column, '/').'[`"\]]?\s*=\s*\?\s*\)?$/i', trim($where)) === 1;
    }

    public function commitsImplicitly(): bool
    {
        return preg_match('/^\s*(?:create|alter|drop|truncate|rename)\b/i', $this->sql) === 1;
    }

    public function writesUntracked(): bool
    {
        return $this->type === QueryType::Other
            && preg_match('/^\s*(?:with\b.*?\b(?:insert\s+into|update\b.*?\bset|delete\s+from|merge\s+into)\b|merge\b|truncate\b|call\b)/is', $this->sql) === 1;
    }

    public function locking(): bool
    {
        return $this->type === QueryType::Select && $this->exclusiveLock !== null;
    }

    private static function table(QueryType $type, string $sql): ?string
    {
        $pattern = match ($type) {
            QueryType::Select, QueryType::Delete => '/\bfrom\s+'.self::NAME.'/i',
            QueryType::Update => '/^\s*update\s+'.self::NAME.'/i',
            QueryType::Insert => '/^\s*(?:insert|replace)\s+(?:or\s+\w+\s+)?into\s+'.self::NAME.'/i',
            default => null,
        };

        return $pattern !== null && preg_match($pattern, $sql, $match) === 1 ? str_replace(['`', '"', '[', ']'], '', $match[1]) : null;
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private static function rows(string $sql, array $bindings): string
    {
        $parts = preg_split('/\swhere\s/i', $sql, 2);
        $where = is_array($parts) ? ($parts[1] ?? null) : null;

        if ($where === null) {
            return '*';
        }

        $count = substr_count($where, '?');

        $encoded = json_encode(array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $count === 0 ? [] : array_slice($bindings, -$count)));

        return $encoded === false ? '*' : $encoded;
    }
}
