<?php

declare(strict_types=1);

use Eznix86\PestStates\Explorer;
use Eznix86\PestStates\Report\Hints;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Stores;
use Eznix86\PestStates\Tests\Fixtures\Laravel\ExternalStore;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Fixtures\UnreducedRun;
use Illuminate\Support\Facades\DB;

/**
 * @param  (Closure(Product): string)|null  $end
 * @return array{failure: string, ends: list<string>, paths: int}
 */
function raceRun(string $method, int $requests, bool $reduce, ?Closure $end = null): array
{
    $ends = [];
    $end ??= fn (Product $product): string => $product->stock.'/'.$product->purchases()->count();

    $call = new CallSpec($method);
    $call->concurrent = $requests;
    $call->limit = 1;
    $call->exact = true;

    $spec = new Spec(Product::factory()->stocked(1));
    $spec->testFile = __FILE__;
    $spec->testName = 'race';
    $spec->calls = [$call];
    $spec->mayThrow = [OutOfStock::class];
    $spec->watching = [Purchase::class];
    $spec->rules = [
        new Rule(RuleKind::EndUp, function (Product $product) use (&$ends, $end): bool {
            $ends[] = $end($product);

            return true;
        }),
        new Rule(RuleKind::Never, fn (Product $product): bool => false),
    ];

    $result = (new Explorer($spec, Stores::for($spec), Settings::DEFAULT_MAX_STEPS, runs: fn (array $prefix): Run => $reduce ? new Run($prefix) : new UnreducedRun($prefix)))->explore();
    $ends = array_values(array_unique($ends));
    sort($ends);

    return [
        'failure' => $result->failure instanceof Failure ? Trace::render($spec, $result, Hints::for($result->failure), null) : '',
        'ends' => $ends,
        'paths' => $result->paths,
    ];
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

it('explores at most half the paths for three unlocked requests', function () {
    $full = raceRun('purchase', 3, false);
    $reduced = raceRun('purchase', 3, true);

    expect($reduced['ends'])->toBe($full['ends'])->not->toBe([])
        ->and($reduced['paths'] * 2)->toBeLessThanOrEqual($full['paths']);
});

it('explores fewer paths with the same ends for three requests in a transaction', function () {
    $full = raceRun('transactionalPurchase', 3, false);
    $reduced = raceRun('transactionalPurchase', 3, true);

    expect($reduced['ends'])->toBe($full['ends'])->not->toBe([])
        ->and($reduced['paths'])->toBeLessThan($full['paths']);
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
    $stocks = fn (): string => implode(',', DB::table('products')->orderBy('id')->pluck('stock')->all());
    $full = raceRun('bump', 3, false, $stocks);
    $reduced = raceRun('bump', 3, true, $stocks);

    expect($reduced['ends'])->toBe($full['ends'])->not->toBe([])->and($reduced['paths'])->toBeLessThan($full['paths']);
});

it('keeps both orders of requests that change the same static after touching different rows', function () {
    DB::table('products')->insert(['stock' => 1]);
    $last = fn (): string => (string) Product::$last;
    $full = raceRun('stamp', 2, false, $last);
    $reduced = raceRun('stamp', 2, true, $last);

    expect($full['ends'])->toBe(['1', '2'])->and($reduced['ends'])->toBe($full['ends']);
});

it('keeps both orders of requests that pass a flag through state Laravel keeps in memory', function (string $method) {
    DB::table('products')->insert(['stock' => 1]);
    config(['session.driver' => 'array']);
    $stocks = fn (): string => implode(',', DB::table('products')->orderBy('id')->pluck('stock')->all());
    $full = raceRun($method, 2, false, $stocks);
    $reduced = raceRun($method, 2, true, $stocks);

    expect($full['ends'])->toHaveCount(2)->and($reduced['ends'])->toBe($full['ends']);
})->with([
    'array cache' => 'relayCache',
    'array session' => 'relaySession',
    'rate limiter' => 'relayLimiter',
]);

it('keeps both orders of requests that pass a flag through a cache it cannot look into', function () {
    app()->afterResolving('cache', fn ($cache) => $cache->extend('external', fn ($app) => $cache->repository(new ExternalStore)));
    config(['cache.stores.external' => ['driver' => 'external'], 'cache.default' => 'external']);
    DB::table('products')->insert(['stock' => 1]);
    $stocks = fn (): string => implode(',', DB::table('products')->orderBy('id')->pluck('stock')->all());
    $full = raceRun('relayCache', 2, false, $stocks);
    $reduced = raceRun('relayCache', 2, true, $stocks);

    expect($full['ends'])->toHaveCount(2)->and($reduced['ends'])->toBe($full['ends']);
});
