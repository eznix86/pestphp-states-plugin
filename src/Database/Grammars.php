<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use LogicException;

final class Grammars
{
    public static function simulating(Connection $connection): Grammar
    {
        return match (true) {
            $connection->getQueryGrammar() instanceof SQLiteGrammar => new SimulatedSqliteGrammar($connection),
            $connection->getQueryGrammar() instanceof MariaDbGrammar => new SimulatedMariaDbGrammar($connection),
            $connection->getQueryGrammar() instanceof MySqlGrammar => new SimulatedMySqlGrammar($connection),
            $connection->getQueryGrammar() instanceof PostgresGrammar => new SimulatedPostgresGrammar($connection),
            default => throw new LogicException(sprintf('concurrently() and mayCrash() support SQLite, MySQL, MariaDB and PostgreSQL, not [%s].', $connection->getDriverName())),
        };
    }
}
