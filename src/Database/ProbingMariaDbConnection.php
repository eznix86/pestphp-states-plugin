<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\MariaDbConnection;

final class ProbingMariaDbConnection extends MariaDbConnection
{
    use Probing;
}
