<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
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
        ->toContain('Hint: Both requests read products, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().');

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
    $message = explorationFailure(fn () => expect(Product::factory()->stocked(1))
        ->canReceive('safePurchase')->concurrently(2)->once()
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class)
        ->toEndUp(fn (Product $product) => $product->purchases()->count() === 0));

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

it('lets the explorer queue the second request behind the third when both wait for the same row', function () {
    $message = explorationFailure(fn () => expect(Product::factory()->stocked(3))
        ->canReceive('lockedInTurn')->concurrently(3)->once()
        ->watching(Purchase::class)
        ->toNever(fn (Product $product): bool => Product::$seen === [0, 2, 1]));

    $locks = array_filter(explode("\n", queryTrace($message)), fn (string $line): bool => str_ends_with($line, 'for update'));

    expect(implode(' ', array_map(fn (string $line): string => substr($line, 0, 2), $locks)))->toBe('#1 #3 #2');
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

it('leaves the transaction the test opened, and the rows in it, as they were', function () {
    DB::beginTransaction();
    DB::table('accounts')->insert(['balance' => 7]);
    $level = DB::transactionLevel();

    sellTwice('safePurchase')();

    expect(DB::transactionLevel())->toBe($level)->and(DB::table('accounts')->count())->toBe(1);

    DB::rollBack();
});
