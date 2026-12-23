<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

interface Latch
{
    public function open(): bool;
}
