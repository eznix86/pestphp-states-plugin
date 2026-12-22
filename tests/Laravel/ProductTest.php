<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Support;
use Illuminate\Support\Facades\DB;

function sellTwice(string $method): Closure
{
    return fn () => expect(Product::factory()->stocked(1))
        ->canReceive($method)->concurrently(2)->once()
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class)
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
}

it('finds the oversell and shows what each request ran', function () {
    $message = explorationFailure(sellTwice('purchase'));

    expect($message)
        ->toContain('1  purchase() ×2, running at the same time')
        ->toContain('stock: 0, purchases: 2')
        ->toContain('#1  select * from products where products.id = 1 limit 1')
        ->toContain('#2  select * from products where products.id = 1 limit 1')
        ->toContain('#1  update products set stock = 0 where products.id = 1')
        ->toContain('#2  update products set stock = 0 where products.id = 1')
        ->toContain('Hint: Both requests read products before either wrote it, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().');

    $queries = array_values(array_filter(explode("\n", $message), fn (string $line): bool => str_contains($line, '#') && str_contains($line, 'products')));
    $firstWrite = array_search(true, array_map(fn (string $line): bool => str_contains($line, 'update'), $queries), true);

    expect(array_slice($queries, 0, (int) $firstWrite))->toHaveCount(2);
});

it('fails a request that throws an exception no one listed, with the exception in the trace', function () {
    $message = explorationFailure(fn () => expect(Product::factory()->stocked(0))
        ->canReceive('purchase')->concurrently(2)->once()
        ->toNever(fn (Product $product) => false));

    expect($message)
        ->toContain('unexpected exception')
        ->toContain('OutOfStock')
        ->toContain('Not listed in mayThrow(), so this is treated as a bug.');
});

it('still oversells inside a transaction when the row is not locked', function () {
    expect(explorationFailure(sellTwice('transactionalPurchase')))->toContain('stock: 0, purchases: 2');
});

it('does not oversell when the row is locked with lockForUpdate, even on SQLite', function () {
    sellTwice('safePurchase')();
});

it('keeps a request away from a row another request locked until that request commits', function () {
    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('safePurchase')->concurrently(2)->interleave([1, 2, 1, 2, 1, 2])
        ->toNever(fn (Product $product) => true));

    expect(queryTrace($message))->toBe(<<<'TRACE'
        #1  begin
        #2  begin
        #1  select * from products where products.id = 1 limit 1 for update
        #1  update products set stock = 0 where products.id = 1
        #1  insert into purchases (product_id) values (1)
        #1  commit
        #2  select * from products where products.id = 1 limit 1 for update
        #2  rollback
        TRACE);
});

it('hands a released row to the request that waited first, even when a later one is scripted before it', function () {
    $message = explorationFailure(fn () => replay(Product::factory()->stocked(3))
        ->mayThrow(OutOfStock::class)
        ->call('readThenLockedPurchase')->concurrently(3)->interleave([1, 1, 3, 2, 1, 1, 1, 2, 2, 2, 3, 3, 3])
        ->toNever(fn (Product $product) => true));

    expect(queryTrace($message))->toBe(<<<'TRACE'
        #1  begin
        #2  begin
        #3  begin
        #1  select * from products where products.id = 1 limit 1
        #1  select * from products where products.id = 1 limit 1 for update
        #3  select * from products where products.id = 1 limit 1
        #2  select * from products where products.id = 1 limit 1
        #1  update products set stock = 2 where products.id = 1
        #1  insert into purchases (product_id) values (1)
        #1  commit
        #3  select * from products where products.id = 1 limit 1 for update
        #3  update products set stock = 1 where products.id = 1
        #3  insert into purchases (product_id) values (1)
        #3  commit
        #2  select * from products where products.id = 1 limit 1 for update
        #2  update products set stock = 0 where products.id = 1
        #2  insert into purchases (product_id) values (1)
        #2  commit
        TRACE);
});

it('lets the explorer queue the second request behind the third when both wait for the same row', function () {
    $message = explorationFailure(fn () => expect(Product::factory()->stocked(3))
        ->canReceive('lockedInTurn')->concurrently(3)->once()
        ->watching(Purchase::class)
        ->toNever(fn (Product $product): bool => Product::$seen === [0, 2, 1]));

    $locks = array_filter(explode("\n", queryTrace($message)), fn (string $line): bool => str_ends_with($line, 'for update'));

    expect(implode(' ', array_map(fn (string $line): string => substr($line, 0, 2), $locks)))->toBe('#1 #3 #2');
});

it('replays the order of the queries it is given', function () {
    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('purchase')->concurrently(2)->interleave([1, 2, 1, 1, 2, 2])
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1));

    expect(queryTrace($message))->toBe(<<<'TRACE'
        #1  select * from products where products.id = 1 limit 1
        #2  select * from products where products.id = 1 limit 1
        #1  update products set stock = 0 where products.id = 1
        #1  insert into purchases (product_id) values (1)
        #2  update products set stock = 0 where products.id = 1
        #2  insert into purchases (product_id) values (1)
        TRACE);
});

it('reports a deadlock when no request can run', function () {
    $level = DB::transactionLevel();

    $message = explorationFailure(sellTwice('upgradingPurchase'));

    expect($message)
        ->toContain('deadlock, after 1 step')
        ->toContain('#1  waiting for a lock: update products set stock = 0 where products.id = 1')
        ->toContain('#2  waiting for a lock: update products set stock = 0 where products.id = 1')
        ->toContain('Every running request waits for a row that another one holds, so none can continue.')
        ->toContain('Hint: Each request holds a shared lock and then tries to write. Take the lock with ->lockForUpdate() from the start.')
        ->and(DB::transactionLevel())->toBe($level);
});

it('does not call two shared locks a deadlock', function () {
    replay(Product::factory()->stocked(1))
        ->call('upgradingPurchase')->concurrently(2)->interleave([1, 1, 1, 1, 2, 2, 2, 2])
        ->mayThrow(OutOfStock::class)
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
});

it('writes replays for a race and a deadlock that fail in a nested process', function (string $method, string $expected) {
    Settings::$writeReplays = true;
    explorationFailure(sellTwice($method));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))->toContain('->call(\''.$method.'\')->concurrently(2)->interleave([');

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain($expected);
})->with([
    'race' => ['purchase', 'toNever broken, after 1 step'],
    'deadlock' => ['upgradingPurchase', 'deadlock, after 1 step'],
]);

it('passes the replay of the race once the code locks the row', function () {
    Settings::$writeReplays = true;
    explorationFailure(sellTwice('purchase'));
    $file = glob(Support::replayFolder().'/*.php')[0];
    file_put_contents($file, str_replace("'purchase'", "'safePurchase'", (string) file_get_contents($file)));

    [$code] = Support::pest([$file]);

    expect($code)->toBe(0);
});

it('tries every other order once the recorded order stops fitting, and fails on one that oversells', function () {
    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('purchase')->concurrently(2)->interleave([3, 3])
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1));

    expect($message)
        ->toContain('The recorded order stopped fitting at query 1. This other order breaks the rule.')
        ->toContain('#2  insert into purchases (product_id) values (1)');
});

it('counts the recorded order as no longer fitting when a request now runs other queries, and fails on another order that oversells', function () {
    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('purchase')->concurrently(2)->interleave([1, 1, 1, 2, 2, 2], ['update products', 'update products', 'update products', 'update products', 'update products', 'update products'])
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1));

    expect($message)->toContain('The recorded order stopped fitting at query 1. This other order breaks the rule.');
});

it('keeps following a recorded order that has no kinds by the request alone', function () {
    replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('purchase')->concurrently(2)->interleave([1, 1, 1, 2, 2, 2])
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
});

it('passes once the recorded order stops fitting and no other order breaks the rule', function () {
    replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->call('safePurchase')->concurrently(2)->interleave([3, 3])
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
});

it('leaves the transaction the test opened, and the rows in it, as they were', function () {
    DB::beginTransaction();
    DB::table('accounts')->insert(['balance' => 7]);
    $level = DB::transactionLevel();

    sellTwice('safePurchase')();

    expect(DB::transactionLevel())->toBe($level)->and(DB::table('accounts')->count())->toBe(1);

    DB::rollBack();
});
