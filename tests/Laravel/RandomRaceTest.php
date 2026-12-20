<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;

function randomOversell(string $method, int $seed): string
{
    Settings::$random = true;
    Settings::$seed = $seed;
    Settings::$walks = 300;

    return explorationFailure(fn () => expect(Product::factory()->stocked(1))
        ->canReceive($method)->concurrently(3)->once()
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class)
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1));
}

it('finds the oversell by walking random orders of the queries', function () {
    expect(randomOversell('purchase', 4))->toContain('purchases: ')->toContain('--random --seed=4');
});

it('walks the same orders with the same seed', function () {
    expect(randomOversell('purchase', 4))->toBe(randomOversell('purchase', 4));
});

it('passes a locked purchase on every walk', function () {
    expect(randomOversell('safePurchase', 4))->toBe('');
});
