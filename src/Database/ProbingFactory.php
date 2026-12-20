<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use InvalidArgumentException;

final class ProbingFactory extends ConnectionFactory
{
    /**
     * @param  array<mixed>  $config
     */
    protected function createConnection($driver, $connection, $database, $prefix = '', array $config = []): Connection
    {
        return match ($driver) {
            'mysql' => new ProbingMySqlConnection($connection, $database, $prefix, $config),
            'mariadb' => new ProbingMariaDbConnection($connection, $database, $prefix, $config),
            'pgsql' => new ProbingPostgresConnection($connection, $database, $prefix, $config),
            default => throw new InvalidArgumentException(sprintf('onConnection() supports MySQL, MariaDB and PostgreSQL, not [%s].', $driver)),
        };
    }
}
