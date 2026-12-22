<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;

it('does not show a request the insert another one has not committed, and shows it after the commit', function () {
    $counts = [];

    expect(Product::factory()->stocked(1))
        ->canReceive('peek')->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toNever(function (Product $product) use (&$counts) {
            $counts[implode(',', Product::$seen)] = true;

            return false;
        });

    ksort($counts);

    expect(array_keys($counts))->toBe(['1,2']);
});

it('shows a plain select the old value of a row another request updated and has not committed, and the new value after the commit', function () {
    $stocks = [];

    expect(Product::factory()->stocked(1))
        ->canReceive('fillOrLook')->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toNever(function (Product $product) use (&$stocks) {
            $stocks[implode(',', Product::$stocks)] = true;

            return false;
        });

    ksort($stocks);

    expect(array_keys($stocks))->toBe(['1,9', '9,9']);
});

it('leaves the rows of every request in place once the step is over', function () {
    expect(Product::factory()->stocked(1))
        ->canReceive('fillOrLook')->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toNever(fn (Product $product) => $product->stock !== 9);
});
