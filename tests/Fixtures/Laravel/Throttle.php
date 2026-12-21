<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

final class Throttle
{
    public function attempt(): void
    {
        if (RateLimiter::attempts('login') > 3) {
            throw new RuntimeException('Too many attempts.');
        }

        RateLimiter::hit('login');
    }
}
