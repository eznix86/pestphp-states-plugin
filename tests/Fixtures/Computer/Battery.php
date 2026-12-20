<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Computer;

interface Battery
{
    public function level(): int;
}
