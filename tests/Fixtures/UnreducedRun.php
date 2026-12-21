<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

use Eznix86\PestStates\Run;

final class UnreducedRun extends Run
{
    public function reduces(): bool
    {
        return false;
    }
}
