<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;

beforeEach(function () {
    Product::$seen = [];
});

it('does not show a request the insert another one has not committed, and shows it after the commit', function () {
    replay(Product::factory()->stocked(1))
        ->watching(Purchase::class)
        ->call('peek')->concurrently(2)->interleave([1, 2, 2, 1])
        ->toNever(fn (Product $product) => false);

    expect(Product::$seen)->toBe([1, 2]);
});

it('shows a plain select the old value of a row another request updated and has not committed', function () {
    Product::$turn = 0;
    Product::$stocks = [];

    replay(Product::factory()->stocked(1))
        ->call('fillOrLook')->concurrently(2)->interleave([1, 2, 1])
        ->toNever(fn (Product $product) => false);

    expect(Product::$stocks)->toBe([1, 9]);
});

it('shows a plain select the new value once the other request committed', function () {
    Product::$turn = 0;
    Product::$stocks = [];

    replay(Product::factory()->stocked(1))
        ->call('fillOrLook')->concurrently(2)->interleave([1, 1, 2])
        ->toNever(fn (Product $product) => false);

    expect(Product::$stocks)->toBe([9, 9]);
});

it('leaves the rows of every request in place once the step is over', function () {
    Product::$turn = 0;
    Product::$stocks = [];

    replay(Product::factory()->stocked(1))
        ->call('fillOrLook')->concurrently(2)->interleave([1, 2, 1])
        ->toNever(fn (Product $product) => $product->stock !== 9);
});
