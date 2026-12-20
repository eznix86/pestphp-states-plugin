<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\MySqlConnection;

final class ProbingMySqlConnection extends MySqlConnection
{
    use Probing;
}
