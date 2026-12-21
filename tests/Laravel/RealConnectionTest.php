<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Account;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Library;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Support;
use Illuminate\Support\Facades\DB;

function onRealDatabase(): void
{
    DB::connection()->getDriverName() === 'sqlite' && test()->markTestSkipped('SQLite has one connection and no row locks: onConnection() needs MySQL or PostgreSQL.');
}

function snapshotIsolation(): bool
{
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'mariadb') {
        return false;
    }

    $row = $connection->selectOne('select @@innodb_snapshot_isolation as enabled');

    return $row !== null && (int) $row->enabled === 1;
}

function sellTwiceForReal(string $method): Closure
{
    return fn () => expect(Product::factory()->stocked(1))
        ->canReceive($method)->concurrently(2)->once()
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class)
        ->onConnection('testing')
        ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
}

it('refuses onConnection on SQLite and says what to do', function () {
    DB::connection()->getDriverName() !== 'sqlite' && test()->markTestSkipped('This is the SQLite error.');

    expect(fn () => expect(Product::factory())->onConnection('testing'))
        ->toThrow(LogicException::class, 'SQLite has no row locks to share: drop onConnection() to use the simulator.');
});

it('refuses a connection that is not in the config', function () {
    expect(fn () => expect(Product::factory())->onConnection('nowhere'))
        ->toThrow(LogicException::class, 'found no database connection named [nowhere]');
});

it('oversells on the real database when the row is not locked', function () {
    onRealDatabase();
    snapshotIsolation() && test()->markTestSkipped('MariaDB with innodb_snapshot_isolation aborts the second write with error 1020, so there is no oversell. The next test covers it.');

    $message = explorationFailure(sellTwiceForReal('transactionalPurchase'));

    expect($message)
        ->toContain('stock: 0, purchases: 2')
        ->toContain('#1  select * from products where products.id = 1 limit 1')
        ->toContain('#2  select * from products where products.id = 1 limit 1');
});

it('does not oversell on the real database when the row is locked with lockForUpdate', function () {
    onRealDatabase();

    sellTwiceForReal('safePurchase')();
});

it('lets the second request wait for the row the first one locked, and lets it through after the commit', function () {
    onRealDatabase();

    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->mayThrow(OutOfStock::class)
        ->onConnection('testing')
        ->call('safePurchase')->concurrently(2)->interleave([1, 2, 1, 2, 1, 2])
        ->toNever(fn (Product $product) => true));

    $lines = array_values(array_filter(array_map('trim', explode("\n", $message)), fn (string $line): bool => str_starts_with($line, '#')));

    expect($lines)->toBe([
        '#1  begin',
        '#2  begin',
        '#1  select * from products where products.id = 1 limit 1 for update',
        '#1  update products set stock = 0 where products.id = 1',
        '#1  insert into purchases (product_id) values (1)',
        '#1  commit',
        '#2  select * from products where products.id = 1 limit 1 for update',
        '#2  rollback',
    ]);
});

it('does not show a request the insert another one has not committed, and shows it after the commit', function () {
    onRealDatabase();
    $seen = [];

    replay(Product::factory()->stocked(1))
        ->watching(Purchase::class)
        ->onConnection('testing')
        ->call('peek')->concurrently(2)->interleave([1, 2, 2, 1])
        ->toNever(function (Product $product) use (&$seen) {
            $seen = Product::$seen;

            return false;
        });

    expect($seen)->toBe([1, 2]);
});

it('finds out from the database that a request waits for a row lock the lock table did not predict', function () {
    onRealDatabase();

    $message = explorationFailure(fn () => replay(Product::factory()->stocked(1))
        ->onConnection('testing')
        ->call('lockEither')->concurrently(2)->interleave([1, 2, 1, 2, 2])
        ->toNever(fn (Product $product) => true));

    $lines = array_values(array_filter(array_map('trim', explode("\n", $message)), fn (string $line): bool => str_starts_with($line, '#')));

    expect($lines)->toBe([
        '#1  begin',
        '#2  begin',
        '#1  select * from products where stock >= 0 for update',
        '#1  select count(*) as aggregate from products',
        '#1  commit',
        '#2  select * from products where products.id = 1 limit 1 for update',
        '#2  select count(*) as aggregate from products',
        '#2  commit',
    ]);
});

it('reports a deadlock the database would have raised, with each request waiting', function () {
    onRealDatabase();

    $level = DB::transactionLevel();
    $message = explorationFailure(sellTwiceForReal('upgradingPurchase'));

    expect($message)
        ->toContain('deadlock, after 1 step')
        ->toContain('#1  waiting for a lock: update products set stock = 0 where products.id = 1')
        ->toContain('#2  waiting for a lock: update products set stock = 0 where products.id = 1')
        ->and(DB::transactionLevel())->toBe($level);
});

it('leaves the watched tables empty after the exploration', function () {
    onRealDatabase();

    sellTwiceForReal('safePurchase')();

    expect(Product::query()->count())->toBe(0)->and(Purchase::query()->count())->toBe(0);
});

it('reports the abort of a stale write when MariaDB uses snapshot isolation', function () {
    snapshotIsolation() || test()->markTestSkipped('Only MariaDB with innodb_snapshot_isolation aborts a stale write.');

    $message = explorationFailure(sellTwiceForReal('transactionalPurchase'));

    expect($message)
        ->toContain('unexpected exception, after 1 step')
        ->toContain('1020 Record has changed since last read');
});

it('writes a replay that records the connection and the interleave, and that fails the same way', function () {
    onRealDatabase();
    snapshotIsolation() && test()->markTestSkipped('The replay of an unlocked race fails with error 1020 on MariaDB with innodb_snapshot_isolation.');
    Settings::$writeReplays = true;
    explorationFailure(sellTwiceForReal('transactionalPurchase'));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))
        ->toContain("->onConnection('testing')")
        ->toContain("->call('transactionalPurchase')->concurrently(2)->interleave([");

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNever broken, after 1 step');
});

it('refuses to empty a watched table that holds rows', function () {
    onRealDatabase();
    DB::table('purchases')->insert(['product_id' => 9]);

    expect(fn () => sellTwiceForReal('safePurchase')())
        ->toThrow(LogicException::class, 'Point the connection at a test database.');

    DB::table('purchases')->delete();
});

it('stops with a clear error instead of hanging when the test holds a transaction on a watched table', function () {
    onRealDatabase();
    DB::beginTransaction();
    DB::table('products')->insert(['stock' => 1]);

    try {
        expect(fn () => sellTwiceForReal('safePurchase')())
            ->toThrow(LogicException::class, 'use DatabaseTruncation for this test');
    } finally {
        DB::rollBack();
    }
});

it('rolls back the real transaction of a request that crashes, and keeps what an autocommit request already wrote', function (string $method, bool $lost) {
    onRealDatabase();

    $run = fn () => expect(Account::factory()->withPeer())
        ->canReceive($method)->with([2], [50])->once()
        ->mayCrash()
        ->onConnection('testing')
        ->toNever(fn (Account $account) => Account::total() !== 200);

    $lost ? expect(explorationFailure($run))->toContain('crashed before: update accounts set balance = balance + 50') : $run();
})->with([
    'no transaction' => ['sendTo', true],
    'in a transaction' => ['safeSendTo', false],
]);

it('empties a table the requests wrote to even when the test does not watch it', function () {
    onRealDatabase();

    expect(Product::factory()->stocked(1))
        ->canReceive('safePurchase')->concurrently(2)->once()
        ->mayThrow(OutOfStock::class)
        ->onConnection('testing')
        ->toNever(fn (Product $product) => false);

    expect(DB::table('purchases')->count())->toBe(0);
});

it('starts every path clean when the requests write to tables that reference each other, and to a table another table references', function () {
    onRealDatabase();

    expect(Library::class)
        ->canReceive('shelve')->concurrently(2)->once()
        ->onConnection('testing')
        ->toNever(fn (Library $library) => false);

    expect(DB::table('authors')->count() + DB::table('books')->count() + DB::table('reviews')->count())->toBe(0);
});
