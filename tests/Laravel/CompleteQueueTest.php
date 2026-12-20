<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

function checkoutWithAJob(): Closure
{
    return fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('checkout')->once()
        ->toNever(fn (Order $order) => false);
}

it('says bounded while a queued job still waits when the steps run out', function () {
    Settings::$stepsOverride = 1;
    checkoutWithAJob()();

    expect(Stats::all()[array_key_last(Stats::all())]['complete'])->toBeFalse();
});

it('says complete once every queued job had its turn', function (int $steps) {
    Settings::$stepsOverride = $steps;
    checkoutWithAJob()();

    expect(Stats::all()[array_key_last(Stats::all())]['complete'])->toBeTrue();
})->with([3, 4, 10]);
