<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Query\Grammars\MySqlGrammar;

final class SimulatedMySqlGrammar extends MySqlGrammar
{
    use Simulated;
}
