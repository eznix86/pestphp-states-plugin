<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use PDO;
use PDOException;
use PDOStatement;

final class EmbeddedPdo extends PDO
{
    public static int $lockTimeouts = 0;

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
        if (self::$lockTimeouts > 0 && str_contains($query, 'for update')) {
            self::$lockTimeouts--;
            $timeout = new PDOException('lock not available');
            $timeout->errorInfo = ['55P03', 7, 'lock not available'];

            throw $timeout;
        }

        return parent::prepare(str_contains($query, '@@') ? 'select 0' : $query, $options);
    }
}
