<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Booking;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;

it('lets a request update its own row by id after another request rolled back', function () {
    expect(Booking::class)
        ->canReceive('reserve')->concurrently(2)->once()
        ->watching(Purchase::class)
        ->mayThrow(OutOfStock::class)
        ->toNever(fn (Booking $booking) => ! Purchase::query()->where('product_id', 2)->exists() && Purchase::query()->count() > 0);
});
