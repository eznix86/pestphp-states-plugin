<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\PostgresConnection;

final class ProbingPostgresConnection extends PostgresConnection
{
    use Probing;

    protected function guardsStatements(): bool
    {
        return $this->transactionLevel() > 0;
    }
}
