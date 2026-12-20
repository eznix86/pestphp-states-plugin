<p align="center"><img src="art/banner.png" alt="Pest States banner"></p>

# Pest States

Pest States is based on TLA+ concepts: state-space exploration, invariants and bounded model checking.

Arch tests for your business rules. The plugin runs your code in every order of calls, every outside-service outcome, every race between requests and every crash point. It gives you the shortest path to a broken rule.

```php
it('never charges twice', function () {
    expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1)
        ->toNeverStall(unless: fn (Order $order) => $order->isCancelled());
});
```

The chain runs one exploration, after its last call. A chain with no rule is an error.

## Setup

```bash
composer require eznix86/pestphp-states-plugin --dev
```

```php
// tests/Pest.php
states()->maxSteps(6)->maxStates(100000)->in('States');
```

`states()->replaysIn('...')` sets the folder for replay files (see Replays).

`states()` is a global function. Pest's own `pest()` object cannot be extended, so there is no `pest()->states()`.

For Laravel, run the test folder with your Laravel or Testbench test case and a database such as SQLite:

```php
pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature', 'States');
```

Laravel is optional. Plain PHP objects work with no Laravel installed.

```bash
php artisan make:state-test CheckoutTest
```

This writes `tests/States/CheckoutTest.php` for the class `App\Checkout`. Use `--subject=App\Services\Checkout` to name another class, and `--force` to overwrite a file. The generated rule throws until you write it, so a new test never passes by accident.

## Subjects

| Subject | Meaning |
|---|---|
| `expect(Wallet::class)` | Built from the class. Under Laravel it comes from the container. |
| `expect(Wallet::class)->with(currency: 'MUR')` | Constructor arguments. |
| `expect(new Wallet(limit: 20))` | A copy of the instance. |
| `expect(Order::factory()->pending())` | An Eloquent factory. It creates the starting rows for every replay. |

Every replay starts from a fresh state. For Eloquent, each replay runs in a transaction inside the test's own transaction and is rolled back. Rules and calls get a model refreshed from the database.

Auto-increment ids do not count as state. Inside a transaction, MySQL cannot reset `AUTO_INCREMENT`, so the raw ids change from one replay to the next. The state and the trace use the order in which a row first showed up instead: the first row is `1`, the next is `2`. Foreign keys that point to those ids are numbered the same way. A foreign key is a declared constraint, or a column named like `order_id` with an `orders` table. Models held by a service or a pending job, and properties named like `orderId`, are numbered the same way. Other integers inside plain objects are not changed.

## Calls and refusals

```php
->canReceive('transfer')->with(['alice', 'bob'], [1, 5])   // every combination
->canReceive('pay')->once()                                // exactly once on every path
->canReceive('retry')->times(3)                            // exactly 3 times, also twice()
->canReceive('cancel')->atMost()->times(3)                 // 0 to 3 times
->canReceive('purchase')->concurrently(2)                  // two requests at the same time
->mayThrow(AlreadyPaid::class)                             // a refusal, not a bug
```

### Call limits

`once()`, `twice()` and `times(n)` mean the same as in Mockery: the call happens exactly n times on every path. `atMost()->times(n)` means n or fewer.

- A path cannot end before every exact count is met. The explorer only offers a call when the steps left are enough for the exact counts still owed.
- A path that ends at `maxSteps`, or stuck, with a count not met is not a valid end. `toEndUp()` and `toNeverStall()` do not look at it.
- `toNever()` still runs after every step.
- When no path can meet the counts, the exploration fails and names the calls, the counts and `maxSteps`:

```
No path calls pay() exactly 1 time and retry() exactly 2 times within maxSteps 2. Raise maxSteps, lower the counts, or use atMost()->times() when the call may be skipped.
```

Use `atMost()` for a call that may never happen, for example a `cancel()` that a path can skip.

## Environment

```php
->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', new TimeoutException))
->shouldReceive('fetchRate')->mayReturn(1.0, 1.2)   // a helper on the subject
->watching(Payment::class, 'ledger')                // more tables that count as state
->ignoring('note')                                  // columns or properties that do not count
->mayCrash()                                        // the process may die before any query
->withQueue()                                       // queued jobs wait, and run as steps (Laravel)
->atTimes('09:00', '23:59', '00:00')                // now() and Carbon take each value, as a choice
->maxSteps(10)
->maxStates(50000)                                  // stop when more states than this are found
```

`maxStates(n)` stops an exploration that grows too large. The limit is 100000 states unless you change it. The exploration also stops when PHP uses 80% of its `memory_limit`. In both cases the test fails and the message gives the states explored, the depth reached and the hint to lower `maxSteps()` or give fewer values to `with()`, `mayReturn()` and `atTimes()`.

Under Laravel, `fake()` binds the fake in the container. The binding is removed after each replay. The subject's table and the watched tables are the state. `created_at` and `updated_at` never count. The trace shows the columns that changed and the row count of each watched table, for example `payments: 2`.

## Queued jobs

`withQueue()` captures the jobs that your code dispatches. They do not run at once. Each pending job is a call that the explorer may make in any later step, so a job can run before or after any other call.

```php
expect(Order::factory()->pending())
    ->withQueue()
    ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
    ->canReceive('checkout')->once()
    ->canReceive('cancel')->atMost()->once()
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (Order $before, Order $after) => $before->status === 'cancelled' && $after->status !== 'cancelled');
```

```
1  checkout(false)                                 queue: [ChargeOrder]
2  cancel()                                        status: 'cancelled'
3  job ChargeOrder  PaymentGateway::charge → 'ok'  status: 'paid', queue: [SendReceipt]  ✗
```

- Laravel only. On a plain subject, `withQueue()` throws.
- A job runs through the container: `handle()` gets its dependencies injected, so fakes from `fake()` reach it.
- A job can dispatch more jobs. They join the queue and become calls too.
- The pending jobs are part of the state, with their queue, connection, delay and attempt. A state with a job waiting is not the same state as one without. Model ids held by a job, as a model or in a property named like `orderId`, are numbered like the rows (see Subjects).
- A job takes one step. `maxSteps` counts it.
- The trace label is the job class, then `on <queue>`, `via <connection>`, `(after 5m)` and `(attempt 2)` when they apply. Queue and connection names are kept and never filter anything.

What each kind of job does:

| Job | Behaviour |
|---|---|
| `->delay(300)`, `later()` | Offered like any job. Running it moves `Carbon::setTestNow()` forward to its due time, never back. The trace shows `job X (after 5m)` and the time. |
| `afterCommit()`, `ShouldQueueAfterCommit` | Captured only when the surrounding transaction commits. Dropped when it rolls back or the process crashes. One transaction at a time is tracked. |
| `dispatch(fn () => ...)` | Runs like any job. The trace shows `job closure at File.php:12`. |
| `Queue::push('Class@method', $data)`, `Queue::push(Class::class, $data)` | Runs `method($job, $data)`, or `handle()` or `fire()` when there is no method. The trace shows `job Class@method`. |
| `Bus::chain([...])` | Only the first link is pending. The next link is offered after the one before it succeeded. A failing link drops the rest and runs the chain's `catch()` callbacks. |
| A job with `$tries` or `failed()` that throws | It is a failure path, not a bug. The job comes back at the end of the queue as `(attempt 2)` until `$tries` is used up, then `failed()` runs. The trace shows `threw TimeoutException, attempt 1 of 3, will retry`. |
| A job without `$tries` or `failed()` that throws | The normal rules: a class in `mayThrow()` is a refusal, any other exception is a bug. |

- A job that throws a class from `mayThrow()` and has no `$tries` or `failed()` is a refusal.
- A job that is not an object or a class name, such as a raw payload, throws a clear error.
- The replay form is `->runJob(ChargeOrder::class)`. A closure or a string job is `->runJob(CallQueuedClosure::class)` or `->runJob('NoteWriter@mark')`. When the same job is pending twice, `->runJob(ChargeOrder::class, 1)` picks the second.

```php
replay(Order::factory()->pending())
    ->withQueue()
    ->fake(PaymentGateway::class, ['charge' => ['ok']])
    ->call('checkout', false)
    ->call('cancel')
    ->runJob(ChargeOrder::class)
    ->toNever(/* ... */);
```

## Time

`atTimes()` sets `now()` and Carbon with `Carbon::setTestNow()` at the start of each step. Each listed value is a choice.

```php
expect(Shift::class)
    ->canReceive('start')->once()
    ->canReceive('end')->once()
    ->atTimes('23:59', '00:00')
    ->toNever(fn (Shift $shift) => $shift->spansTwoDays());
```

```
1  start() at 2026-12-20 23:59
2  end()   at 2026-12-21 00:00  ✗
```

- It works on plain subjects too, when `nesbot/carbon` is installed. Without Carbon it throws a clear error.
- A time of day such as `'09:00'` is on the day of the exploration. Time does not go back: a time of day that is earlier than the one before it is on the next day, so `'23:59'` then `'00:00'` crosses midnight and any decreasing pair counts as a midnight crossing.
- A value with a date, such as `'2026-01-31 23:59'`, is that exact moment.
- The time is part of the state.
- The real time comes back after the exploration, also when it fails.
- The trace shows the time of each step. The replay form is `->call('end')->at('00:00')`.

## Rules

```php
->toNever(fn (Order $o) => $o->payments()->count() > 1)
->toNever(fn (Order $before, Order $after) => $after->total < $before->total)
->toEndUp(fn (Order $o) => $o->isPaid() || $o->isCancelled())
->whenever(fn (Order $o) => $o->isPaid())->toEndUp(fn (Order $o) => $o->isShipped())
->toNeverStall()
->toNeverStall(unless: fn (Order $o) => $o->isCancelled())   // these states are an end, not a stall
->not->toNever(fn (Wallet $w) => $w->balance() < 0)          // the bug must exist
```

## Races

`concurrently(2)` runs each request in its own fiber. A request pauses before every query. The explorer chooses which request goes next, in every possible order.

All requests share one database connection, so locks are simulated:

- `DB::transaction()` is tracked for each request. A rollback undoes only the writes of that request.
- `lockForUpdate()` and `sharedLock()` count as locks, on SQLite too.
- An `update` or `delete` locks the rows it matches until the request commits.
- A request that needs a row another request holds waits until that request commits or rolls back.
- When no request can run, the exploration fails with a deadlock.

```
1  purchase() ×2, running at the same time    stock: 0, purchases: 2  ✗
   #1  select * from products where products.id = 1 limit 1
   #2  select * from products where products.id = 1 limit 1
   #1  update products set stock = 0 where products.id = 1
   ...
Hint: Both requests read products before either wrote it, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
```

Limits of the simulation:

- A row is identified by the values in the `where` of the query. Two queries with equal values hit the same row.
- A plain `select` is never blocked, and it can see the uncommitted writes of another request.
- Requests of one step all use the same arguments.
- The simulator runs on SQLite, MySQL, MariaDB and PostgreSQL. The test suite covers all four.
- Use the real database (below) when a plain `select` must not see uncommitted rows.

## Real database

`onConnection()` gives each request its own connection. The database does the isolation and the row locking, and the explorer still chooses which request runs the next query.

```php
expect(Product::factory()->stocked(1))
    ->canReceive('safePurchase')->concurrently(2)->once()
    ->mayThrow(OutOfStock::class)
    ->watching(Purchase::class)
    ->onConnection('mysql')
    ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
```

`onConnection('name')` takes a connection of `config/database.php` that uses MySQL, MariaDB or PostgreSQL. On SQLite it throws, because SQLite has one writer and no row locks to share. Drop `onConnection()` there.

| | Simulator (default) | `onConnection()` |
|---|---|---|
| Databases | SQLite, MySQL, MariaDB, PostgreSQL | MySQL, MariaDB, PostgreSQL |
| Connections | one, shared | one for each request |
| A plain `select` | sees uncommitted rows of other requests | sees what the database isolation level shows |
| Row locks | predicted from the `where` values | taken by the database |
| Rollback | replays the writes of the other requests | real `ROLLBACK` |
| Starting rows | inside the test transaction | committed, then removed |

MariaDB 11.6 and later set `innodb_snapshot_isolation` on. The database then aborts the second write of an unlocked race with error 1020 (`Record has changed since last read`), so the explorer reports an unexpected exception and not an oversell. Set `innodb_snapshot_isolation=OFF` to see the oversell.

How it works:

- A request that would wait for a row lock is found out by the database. Each request connection runs with a very short lock timeout (PostgreSQL `lock_timeout` 100 ms, MySQL `innodb_lock_wait_timeout` 1 s). A statement that times out means "blocked": the explorer runs another request, and tries the statement again after another request commits, rolls back or crashes. The process never hangs on a lock. PostgreSQL statements run inside a savepoint so a timeout does not abort the transaction.
- The lock table of the simulator is still used to skip statements that surely wait. This saves the 1 s MySQL timeout on most paths.
- When every request waits, the exploration fails with a deadlock. A `1213` (MySQL) or `40P01` (PostgreSQL) error from the database is reported the same way.
- Before each replay the explorer empties the model table of the factory subject and the tables of `watching()`, then creates the subject. It empties them again at the end. Rows are committed, so another connection can see them.
- The explorer refuses to start when one of these tables already holds rows, so a development database is never wiped by mistake. Point the connection at a test database.
- Every table that your code writes must be in `watching()`. A table that is not listed is not emptied.
- A transaction the test left open on a watched table, as `RefreshDatabase` does after the test wrote there, would hold locks that the explorer must take. The explorer stops with an error that names `DatabaseTruncation` instead of hanging. Tests of the simulator keep working inside `RefreshDatabase`.
- Replays record it: `->onConnection('mysql')` and the `interleave()` list.

## Running the test suites

SQLite is the default and needs no server:

```bash
composer test
```

The Laravel tests also run on a real MySQL, MariaDB and PostgreSQL. Create an empty database `pest_states_test` on each server. The tests empty the tables of that database and nothing else.

```bash
composer test:mysql   # 127.0.0.1:3307, user root, no password
composer test:mariadb # 127.0.0.1:3306, user root, no password
composer test:pgsql   # 127.0.0.1:5432, user postgres, no password
```

Change the server with `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD`. Two runs against one database wait for each other: a lock file in the system temp folder lets one run go at a time. The lock goes away with the process, so a killed run blocks nobody. SQLite runs do not wait. Each test of this suite that writes a replay writes it in its own folder under `.replays/`, and deletes it after the test. `DB_CONNECTION` is `sqlite` (default), `mysql`, `mariadb` or `pgsql`:

```bash
DB_CONNECTION=pgsql DB_PORT=5434 vendor/bin/pest tests/Laravel
```

The tests that use `onConnection()` skip themselves on SQLite.

## Crashes

`mayCrash()` lets the process die before any query. The crashed request loses its uncommitted work and keeps its committed work. The trace shows `crashed before: <sql>`. A transfer of two queries without a transaction leaves half of the money moved. The same transfer in `DB::transaction()` passes.

## Replays

A failure writes a replay test in a `Replays` folder next to the failing test file. It follows the exact path and explores nothing.

To write the replays elsewhere, call `states()->replaysIn('storage/replays')` in `tests/Pest.php`, or set the `PEST_STATES_REPLAYS` environment variable. A relative folder is relative to the file that calls `replaysIn()`. The call wins over the variable. To run a replay from that folder, name each folder so that it is a valid PHP namespace part: it cannot start with a digit.

```php
replay(Product::factory()->stocked(1))
    ->mayThrow(OutOfStock::class)
    ->call('purchase')->concurrently(2)->interleave([1, 2, 1, 1, 2, 2])
    ->toNever(fn (Product $product) => $product->purchases()->count() > 1);
```

`interleave()` lists which request runs each query. A negative number means that request crashes before its next query.

A replay of a class subject does not seed rows. Use a factory subject if the test needs starting rows.

## Output

A test that passes shows the size of its exploration on its own line:

```
✓ it never charges twice  312 states · 6 steps · 0.84s
```

A test with several explorations shows the sum of the states, the largest depth and the sum of the seconds. A failing test shows the numbers in its message.

The compact printer and `--parallel` print dots, so there is no line for each test. In those two modes only, a `States explored:` block after the run lists one line for each exploration. Under `--parallel` each worker writes its lines to a temporary file and the main process merges them, prints them and deletes the files.

## Options

```bash
./vendor/bin/pest tests/States --steps=10
./vendor/bin/pest --no-replays
```

## License

MIT. Copyright (c) Bruno Bernard. See LICENSE.md.
