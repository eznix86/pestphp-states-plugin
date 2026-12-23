<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Eznix86\PestStates\Database\Backend;

final class ScriptedBackend implements Backend
{
    use ScriptsBackend;
}
