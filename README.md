<p align="center"><img src="art/banner.png" alt="Pest States banner"></p>

# Pest States

**Arch tests for your business rules.** Based on TLA+ concepts.

Pest States runs your real code in every order of calls, every outcome of an outside service, every race between requests and every crash. When a rule breaks, it shows you the shortest path to the bug.

```php
it('never charges twice', function () {
    expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake
            ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1);
});
```

```
toNever broken, after 2 steps · 5 states

  new Order
  1  pay(100)    PaymentGateway::charge → TimeoutException  status: 'unknown', payments: 1
  2  retry(100)  PaymentGateway::charge → 'ok'              status: 'paid', payments: 2  ✗

  app/Models/Order.php:58

Rule broken: toNever(fn (Order $order) => $order->payments()->count() > 1)
Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded.
Send an idempotency key with each call, or check for an earlier attempt before retrying.
Saved replay: tests/States/Replays/CheckoutNeverChargesTwiceTest.php
```

## Contents

- [Installation](#installation)
- [Writing a state test](#writing-a-state-test)
- [Rules](#rules)
- [Outside services](#outside-services)
- [Races](#races)
- [Crashes](#crashes)
- [Queued jobs](#queued-jobs)
- [Time](#time)
- [Replays](#replays)
- [Coverage notes](#coverage-notes)
- [Large models](#large-models)
- [Mutation testing](#mutation-testing)
- [Configuration](#configuration)
- [Limits](#limits)
- [Contributing](#contributing)
- [License](#license)

## Installation

```bash
composer require eznix86/pestphp-states-plugin --dev
```

Add the folder for your state tests in `tests/Pest.php`:

```php
states()->maxSteps(6)->in('States');
```

With Laravel, also run that folder with your test case and a database:

```php
pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature', 'States');
```

Laravel is optional. Plain PHP classes work without it.

Create a new state test:

```bash
php artisan make:state-test CheckoutTest --subject=App\\Services\\Checkout
```

## Writing a state test

A state test has three parts: **what** to explore, **which calls** it may make, and **which rules** must hold.

### What to explore

```php
expect(Wallet::class)                          // built from the class (from the container under Laravel)
expect(Wallet::class)->with(currency: 'MUR')   // with constructor arguments
expect(new Wallet(limit: 20))                  // from an instance
expect(Order::factory()->pending())            // from an Eloquent factory
```

Every path starts again from this starting state.

### Which calls

```php
->canReceive('deposit')->with([1, 5, 10])               // try each value
->canReceive('transfer')->with(['alice', 'bob'], [1, 5]) // try every combination
->canReceive('pay')->once()                              // exactly once on every path
->canReceive('retry')->times(3)                          // exactly 3 times (also twice())
->canReceive('cancel')->atMost()->times(3)               // 0 to 3 times
```

A call that throws an exception you list with `mayThrow()` is refused: the path stops, and it is not a bug. Any other exception fails the test.

```php
->mayThrow(InsufficientFunds::class, AlreadyPaid::class)
```

### Which state counts

For Eloquent subjects, the subject's table is the state. Add other tables, and leave out columns that do not matter:

```php
->watching(Payment::class, Shipment::class)
->ignoring('note', 'last_seen_at')
```

## Rules

```php
// must never happen
->toNever(fn (Order $o) => $o->payments()->count() > 1)

// with two parameters, compares each step with the one before
->toNever(fn (Order $before, Order $after) => $after->total < $before->total)

// must be true at the end of every path
->toEndUp(fn (Order $o) => $o->isPaid() || $o->isCancelled())

// once this is true, that must follow
->whenever(fn (Order $o) => $o->isPaid())->toEndUp(fn (Order $o) => $o->isShipped())

// there is always a call that is allowed, except in a final state
->toNeverStall(unless: fn (Order $o) => $o->isCancelled())

// the bug must exist (for regression tests and teaching)
->not->toNever(fn (Wallet $w) => $w->balance() < 0)
```

You can chain several rules. They are all checked in one exploration.

A path ends when no call is allowed, or when `maxSteps` cuts it in a new state. A path that returns to a state already seen is not an end.

## Outside services

Fake a service and list its possible outcomes. Each outcome is explored.

```php
->fake(PaymentGateway::class, fn ($fake) => $fake
    ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
```

Under Laravel the fake is bound in the container, so your code gets it wherever it resolves the service.

To stub a helper on the subject itself, such as an exchange rate:

```php
expect(Invoice::class)
    ->shouldReceive('fetchRate')->mayReturn(1.0, 1.2)
    ->canReceive('finalize')
```

## Races

Run two requests at the same time. Every order of their queries is tried.

```php
expect(Product::factory()->stocked(1))
    ->canReceive('purchase')->concurrently(2)
    ->watching(Purchase::class)
    ->toNever(fn (Product $p) => $p->purchases()->count() > 1);
```

```
1  purchase() ×2, running at the same time    stock: 0, purchases: 2  ✗
   #1  select * from products where products.id = 1
   #2  select * from products where products.id = 1
   #1  update products set stock = 0 where products.id = 1
   #2  update products set stock = 0 where products.id = 1

Hint: Both requests read products before either wrote it, with no lock.
Lock the row with ->lockForUpdate() inside DB::transaction().
```

`lockForUpdate()`, `sharedLock()` and transactions are respected, so a fixed version passes. Deadlocks are reported.

A request sees its own writes and the rows other requests committed. It does not see rows another request wrote and has not committed (read committed). Queries of different requests that touch different tables or different rows by id are tried in one order only, so races stay cheap.

As in production, each request gets its own copy of the subject and its own container singletons. Only the database and the fakes are shared. Static properties are shared too: a request that changes one is tried in every order against the others. Every path starts from the statics of your classes as they were before the exploration, and they are put back when it ends.

When several requests run at once, the simulator needs a primary key on every table they write to, and no binary column. Otherwise it stops and names the table: use `onConnection()` for such a table.

By default, the requests share one connection and the locks are simulated. This works on SQLite, MySQL, MariaDB and PostgreSQL. To let the database itself handle isolation and locks, give each request its own connection:

```php
->onConnection('mysql')   // MySQL, MariaDB or PostgreSQL
```

With `onConnection()`, the explorer empties the watched tables, and every table the requests wrote to, after each path. It refuses to run if the watched tables already hold data, so use a test database.

## Crashes

```php
->mayCrash()
```

The process may die before any query. Uncommitted work is lost, and committed work stays. This finds half-done work, such as a transfer that debits one account and never credits the other.

## Queued jobs

```php
->withQueue()
```

Dispatched jobs do not run at once. Each one becomes a step that can run later, before or after any other call. This finds bugs such as a charge job that runs after the order was cancelled.

Delays, `afterCommit`, closure jobs, chains, retries (`$tries`) and `failed()` are all supported. Laravel only.

## Time

```php
->atTimes('09:00', '23:59', '00:00')
```

`now()` takes each of these values at each step. Time only moves forward, so `'23:59'` then `'00:00'` crosses midnight. Use a full date, such as `'2026-01-31 23:59'`, for an exact moment. Needs `nesbot/carbon`.

## Replays

When a test fails, Pest States writes a replay: a normal Pest test that follows the exact failing path. It explores nothing, so it runs at once.

```php
it('replay: never charges twice', function () {
    replay(Order::factory()->pending())
        ->fake(PaymentGateway::class, ['charge' => [new TimeoutException, 'ok']])
        ->call('pay', 100)
        ->call('retry', 100)
        ->toNever(fn (Order $o) => $o->payments()->count() > 1);
});
```

1. Run the replay while you fix the bug: red, then green.
2. Run the state test again to look for other paths to the same bug.
3. Commit the replay as a regression test.

A race replay follows its recorded query order for as long as the code still runs the same queries. After a fix the code may run others, and the recorded order stops fitting. The replay then tries every remaining order, and it fails only if one of them breaks a rule.

Replays go into a `Replays` folder next to the failing test. To change the folder, use `states()->replaysIn('Replays')` in `tests/Pest.php` (relative to that file) or the `PEST_STATES_REPLAYS` variable. To turn them off, run with `--no-replays`.

## Coverage notes

After the run, Pest States lists what a passing test never used:

```
Coverage notes:
  it never charges twice
    ⚠ Calls never allowed, always refused: cancel()
    ⚠ Fake outcomes never reached: PaymentGateway::charge → TimeoutException
```

- A call is never allowed when every try ends in a refusal.
- A call is never offered when `maxSteps` and the call counts leave no room for it.
- A fake outcome is never reached when no path returns it.

The test still passes. To fail on a note, add `->strict()` to the test, or `states()->strict()` to a folder.

## Large models

When the full search is too big, walk random paths instead:

```bash
./vendor/bin/pest tests/States --random --seed=42 --walks=1000
```

Each walk makes up to `maxSteps` calls, with random values, outcomes and query orders. The default is 1000 walks. A failure prints the seed:

```
Random run: repeat it with --random --seed=42
```

The same seed walks the same paths. A random run can miss a bug, and its path is not always the shortest. It does not check `toNeverStall()`.

## Mutation testing

Name the class under test in the state test, then run Pest with `--mutate`:

```php
mutates(App\Services\Checkout::class);
```

```bash
./vendor/bin/pest tests/States --mutate
```

Mutation testing needs a coverage driver, such as pcov.

## Configuration

In `tests/Pest.php`, for a whole folder:

```php
states()
    ->maxSteps(6)            // calls per path
    ->maxStates(100000)      // stop when the exploration grows too large
    ->strict()               // fail on coverage notes
    ->replaysIn('Replays')    // tests/Replays
    ->in('States');
```

On one test, `->maxSteps()` and `->maxStates()` override the folder values, and `->strict()` turns strict on.

From the command line:

```bash
./vendor/bin/pest tests/States --steps=10   # search deeper for this run
./vendor/bin/pest tests/States --random --seed=42 --walks=1000   # walk random paths
./vendor/bin/pest --no-replays              # write no replay files
./vendor/bin/pest --exclude-group=states    # skip state tests in fast runs
```

A passing test shows the size of its exploration:

```
✓ it never charges twice  312 states · complete · 0.84s
✓ it never charges twice  312 states · 6 steps (bounded) · 0.84s
```

`complete` means every state the listed calls and values can reach was reached and checked. It stays `complete` with a higher `--steps`. `bounded` means `maxSteps` cut the search: raise `--steps` to look further.

## Limits

- **Only what you list.** Only the calls, values and outcomes you list are explored. `complete` is true for those.
- **Your rules are the check.** A rule you did not write is never checked. Coverage notes show what the rules never reached.
- **Cost.** Time grows with the number of paths. Keep `maxSteps` small, give few values, or use `--random`.
- **Simulated races.** Without `onConnection()`, requests see only committed rows (read committed). They do not model repeatable read, gap locks or snapshot errors. Use `onConnection()` for those.

Out of scope: several servers, external caches, and Redis locks that expire.

## Contributing

```bash
composer test           # rector, pint, phpstan and the suite on SQLite
composer test:mutate    # mutation testing on SQLite, minimum score 80
composer test:mysql     # 127.0.0.1:3307, root
composer test:mariadb   # 127.0.0.1:3306, root
composer test:pgsql     # 127.0.0.1:5432, postgres
```

The database suites need an empty `pest_states_test` database. Change the server with `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD`.

The plugin is tested with itself: see tests/States/Self.

## License

MIT. Copyright (c) Bruno Bernard. See [LICENSE.md](LICENSE.md).
