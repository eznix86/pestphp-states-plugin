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

By default, the requests share one connection and the locks are simulated. This works on SQLite, MySQL, MariaDB and PostgreSQL. To let the database itself handle isolation and locks, give each request its own connection:

```php
->onConnection('mysql')   // MySQL, MariaDB or PostgreSQL
```

With `onConnection()`, the explorer empties the watched tables before each path. It refuses to run if they already hold data, so use a test database.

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

Replays go into a `Replays` folder next to the failing test. To change the folder, use `states()->replaysIn('Replays')` in `tests/Pest.php` (relative to that file) or the `PEST_STATES_REPLAYS` variable. To turn them off, run with `--no-replays`.

## Configuration

In `tests/Pest.php`, for a whole folder:

```php
states()
    ->maxSteps(6)            // calls per path
    ->maxStates(100000)      // stop when the exploration grows too large
    ->replaysIn('Replays')    // tests/Replays
    ->in('States');
```

On one test, `->maxSteps()` and `->maxStates()` override the folder values.

From the command line:

```bash
./vendor/bin/pest tests/States --steps=10   # search deeper for this run
./vendor/bin/pest --no-replays              # write no replay files
./vendor/bin/pest --exclude-group=states    # skip state tests in fast runs
```

A passing test shows the size of its exploration:

```
✓ it never charges twice  312 states · 6 steps · 0.84s
```

## Limits

- **Bounded.** Only the calls, values, steps and outcomes you list are explored.
- **Your rules are the check.** A rule you did not write is never checked.
- **Cost.** Time grows with the number of paths. Keep `maxSteps` small and give few values.
- **One app.** Several servers, external caches and expiring Redis locks are not modelled.
- **Simulated races.** Without `onConnection()`, a plain `select` can see another request's uncommitted rows.

## Contributing

```bash
composer test           # rector, pint, phpstan and the suite on SQLite
composer test:mysql     # 127.0.0.1:3307, root
composer test:mariadb   # 127.0.0.1:3306, root
composer test:pgsql     # 127.0.0.1:5432, postgres
```

The database suites need an empty `pest_states_test` database. Change the server with `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD`.

## License

MIT. Copyright (c) Bruno Bernard. See [LICENSE.md](LICENSE.md).
