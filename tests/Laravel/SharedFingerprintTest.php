<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Throttle;
use Illuminate\Support\Facades\RateLimiter;

it('finds the fourth attempt that a rate limiter lets through', function () {
    $message = explorationFailure(fn () => expect(Throttle::class)
        ->canReceive('attempt')
        ->mayThrow(RuntimeException::class)
        ->toNever(fn () => RateLimiter::attempts('login') > 3));

    expect($message)->toContain('toNever broken, after 4 steps');
});
