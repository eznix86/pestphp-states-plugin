<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Illuminate\Support\Facades\DB;

/**
 * @return array{failure: string, ends: list<string>, paths: int}
 */
function raceRun(string $method, int $requests, bool $reduce): array
{
    Settings::$reduceRaces = $reduce;
    Product::$turn = 0;
    $ends = [];

    $failure = explorationFailure(function () use ($method, $requests, &$ends) {
        return expect(Product::factory()->stocked(1))
            ->canReceive($method)->concurrently($requests)->once()
            ->mayThrow(OutOfStock::class)
            ->watching(Purchase::class)
            ->toEndUp(function (Product $product) use (&$ends): bool {
                $ends[] = $product->stock.'/'.$product->purchases()->count();

                return true;
            })
            ->toNever(fn (Product $product) => false);
    });

    $ends = array_values(array_unique($ends));
    sort($ends);

    return ['failure' => $failure, 'ends' => $ends, 'paths' => Stats::all()[array_key_last(Stats::all())]['paths']];
}

it('reaches the same end states with fewer paths', function (string $method, int $requests) {
    $full = raceRun($method, $requests, false);
    $reduced = raceRun($method, $requests, true);

    expect($reduced['ends'])->toBe($full['ends'])->not->toBe([])
        ->and($reduced['failure'] === '')->toBe($full['failure'] === '')
        ->and($reduced['paths'])->toBeLessThanOrEqual($full['paths']);
})->with([
    'unlocked, 2 requests' => ['purchase', 2],
    'unlocked, 3 requests' => ['purchase', 3],
    'in a transaction, 2 requests' => ['transactionalPurchase', 2],
    'in a transaction, 3 requests' => ['transactionalPurchase', 3],
    'locked, 2 requests' => ['safePurchase', 2],
    'locked, 3 requests' => ['safePurchase', 3],
    'insert then count, 3 requests' => ['peek', 3],
]);

it('explores far fewer paths for three unlocked requests', function () {
    $full = raceRun('purchase', 3, false);
    $reduced = raceRun('purchase', 3, true);

    expect($full['paths'])->toBe(703)->and($reduced['paths'])->toBe(104);
});

it('explores fewer paths for three requests in a transaction', function () {
    $full = raceRun('transactionalPurchase', 3, false);
    $reduced = raceRun('transactionalPurchase', 3, true);

    expect($full['paths'])->toBe(133)->and($reduced['paths'])->toBe(67);
});

it('finds the same deadlock', function (int $requests) {
    $full = raceRun('upgradingPurchase', $requests, false);
    $reduced = raceRun('upgradingPurchase', $requests, true);

    expect($full['failure'])->toContain('deadlock, after 1 step')
        ->and($reduced['failure'])->toContain('deadlock, after 1 step')
        ->and($reduced['failure'])->toContain('Every running request waits for a row that another one holds');
})->with([2, 3]);

it('finds the oversell with the reduction on, whatever the number of requests', function (int $requests) {
    $message = explorationFailure(function () use ($requests) {
        Settings::$reduceRaces = true;

        return expect(Product::factory()->stocked(1))
            ->canReceive('purchase')->concurrently($requests)->once()
            ->mayThrow(OutOfStock::class)
            ->watching(Purchase::class)
            ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
    });

    expect($message)->toContain('purchases: 2');
})->with([2, 3]);

it('does not order requests that touch different rows of one table', function () {
    DB::table('products')->insert(['stock' => 1]);
    $full = raceRunOnTwoRows(false);
    $reduced = raceRunOnTwoRows(true);

    fwrite(STDERR, json_encode([$full, $reduced]))."\n";
    expect($reduced['ends'])->toBe($full['ends'])->not->toBe([])->and($reduced['paths'])->toBeLessThan($full['paths']);
});

function raceRunOnTwoRows(bool $reduce): array
{
    Settings::$reduceRaces = $reduce;
    Product::$turn = 0;
    $ends = [];

    expect(Product::factory()->stocked(1))
        ->canReceive('bump')->concurrently(3)->once()
        ->toEndUp(function () use (&$ends): bool {
            $ends[] = implode(',', DB::table('products')->orderBy('id')->pluck('stock')->all());

            return true;
        })
        ->toNever(fn (Product $product) => false);

    $ends = array_values(array_unique($ends));
    sort($ends);

    return ['ends' => $ends, 'paths' => Stats::all()[array_key_last(Stats::all())]['paths']];
}
