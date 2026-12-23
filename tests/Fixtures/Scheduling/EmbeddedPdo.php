<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use PDO;
use PDOStatement;

final class EmbeddedPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        parent::exec('create table items (id integer primary key, v text)');
    }

    public function exec(string $statement): int|false
    {
        return str_starts_with($statement, 'set ') ? 0 : parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_contains($query, '@@') ? 'select 0' : $query, $options);
    }
}
