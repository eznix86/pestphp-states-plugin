<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Query\Grammars\PostgresGrammar;

final class SimulatedPostgresGrammar extends PostgresGrammar
{
    use Simulated;
}
