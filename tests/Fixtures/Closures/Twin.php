<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Closures;

use Closure;

final class Twin
{
    public static function sameLineInAnotherFile(): Closure
    {
        return fn ($n) => 'twin';
    }
}
