<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Explorer;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Sealed
{
    public function open(): never
    {
        throw new NotAllowed;
    }
}
