<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Query\Grammars\MariaDbGrammar;

final class SimulatedMariaDbGrammar extends MariaDbGrammar
{
    use Simulated;
}
