<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Booking;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;

it('lets a request update its own row by id after another request rolled back', function () {
    replay(Booking::class)
        ->watching(Purchase::class)
        ->mayThrow(OutOfStock::class)
        ->call('reserve')->concurrently(2)->interleave([1, 2, 1, 2, 2])
        ->toNever(fn (Booking $booking) => ! Purchase::query()->where('product_id', 2)->exists() && Purchase::query()->count() > 0);
});
