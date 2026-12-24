<p align="center"><img src="art/banner.png" alt="Pest States banner"></p>

# Pest States

**Arch tests for your business rules.** Based on TLA+ concepts.

Pest States runs your real code in every order of calls, every outcome of an outside service, every race between requests and every crash. When a rule breaks, it shows you the shortest path to the bug.

```php
final class OrderScenario implements Scenario
{
    public function start(): void
    {
        Order::factory()->create(['id' => 1]);
    }

    public function pay(PayOrder $action, int $amount): void
    {
        $action->handle(Order::findOrFail(1), $amount);
    }

    public function retry(PayOrder $action, int $amount): void
    {
        $action->handle(Order::findOrFail(1), $amount);
    }

    public function cancel(CancelOrder $action): void
    {
        $action->handle(Order::findOrFail(1));
    }
}

it('never charges twice', function () {
    expect(OrderScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake
            ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1);
});
```

```
it never charges twice: toNever broken, after 2 steps · 8 states

    OrderScenario::start()
    1  pay(100)    PaymentGateway::charge → TimeoutException  payments: 1, orders#1.status: 'unknown'
    2  retry(100)  PaymentGateway::charge → 'ok'              payments: 2, orders#1.status: 'paid'     ✗

    tests/Fixtures/Scenario/Docs/Pay/PayOrder.php:33

  Rule broken: toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1)
  Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.
```

## Contents

- [Installation](#installation)
- [Writing a state test](#writing-a-state-test)
- [Rules](#rules)
- [Liveness](#liveness)
- [Outside services](#outside-services)
- [Races](#races)
- [Crashes](#crashes)
- [Queued jobs](#queued-jobs)
- [Notifications](#notifications)
- [Time](#time)
- [Subjects with a constructor (old style)](#subjects-with-a-constructor-old-style)
- [Coverage notes](#coverage-notes)
- [Large models](#large-models)
- [Mutation testing](#mutation-testing)
- [Configuration](#configuration)
- [Limits](#limits)
- [Contributing](#contributing)
- [License](#license)

## Installation

Requirements: PHP 8.4 or newer, Pest 5 and PHPUnit 13.

```bash
composer require --dev phpunit/phpunit:^13 eznix86/pestphp-states-plugin -W
```

A fresh Laravel app pins PHPUnit 12, so name `phpunit/phpunit:^13` in the same command. If Composer asks, allow the Pest plugin:

```bash
composer config allow-plugins.pestphp/pest-plugin true
```

When there is no `tests/Pest.php`, create it:

```bash
vendor/bin/pest --init
```

Create the folder for your state tests, then add it in `tests/Pest.php`:

```bash
mkdir tests/States
```

```php
states()->maxSteps(6)->in('States');
```

`states()->in('States')` throws when the folder does not exist.

With Laravel, also run that folder with your test case and a database. In the file that `pest --init` made, add `'States'` to `->in()` and uncomment `RefreshDatabase`:

```php
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'States');
```

Laravel is optional. Plain PHP classes work without it, but each class under test must be autoloadable, for example with a PSR-4 entry in `composer.json`.

The package ships a Laravel Boost skill, `pest-states-testing`. Run `php artisan boost:update` in a terminal and select `eznix86/pestphp-states-plugin` when Boost lists the new package. The Composer hook skips this prompt, so run the command yourself.

Create a new state test:

```bash
php artisan make:state-test CheckoutTest --subject=App\\Services\\Checkout
```

## Writing a state test

A state test has three parts: **what** to explore, **which calls** it may make, and **which rules** must hold.

### What to explore

Write a scenario: a class with a `start()` method that makes the rows, and one method per call. It implements `Scenario`.

```php
final class OrderScenario implements Scenario
{
    public function start(): void
    {
        Order::factory()->create(['id' => 1]);
    }

    public function charge(ChargeOrder $action): void
    {
        $action->handle(Order::findOrFail(1));
    }

    public function refund(RefundOrder $action, int $cents): void
    {
        $action->handle(Order::findOrFail(1), new Money($cents));
    }
}

expect(OrderScenario::class)
```

Your actions and services work as they are. Inject the action as a parameter of the call method. The container builds the leading parameters, and `with()` gives the last ones (`$cents` above). A scenario has no constructor, no getters and no copy of your logic: it only calls your code.

`start()` runs once on every path, before the first call. It takes no arguments and it is not a call you can list. It does not run again for the requests of a race. A scenario needs Laravel and a database.

Every path starts again from the rows `start()` wrote. The tables `start()` writes to are watched without `watching()`.

Rules read the rows through `State`, see [Rules](#rules). A subject with a constructor, a plain PHP class or a factory still works, see [Subjects with a constructor (old style)](#subjects-with-a-constructor-old-style).

### Which calls

```php
->canReceive('deposit')->with([1, 5, 10])               // try each value
->canReceive('transfer')->with(['alice', 'bob'], [1, 5]) // try every combination
->canReceive('pay')->once()                              // exactly once on every path
->canReceive('retry')->times(3)                          // exactly 3 times (also twice())
->canReceive('cancel')->atMost()->times(3)               // 0 to 3 times
```

Call `with()` after `canReceive()`. On a scenario, it fills the last parameters of the call method.

A call that throws an exception you list with `mayThrow()` is refused: the path stops, and it is not a bug. Any other exception fails the test.

```php
->mayThrow(InsufficientFunds::class, AlreadyPaid::class)
```

### Which state counts

The tables `start()` writes to are the state. Add the other tables a rule reads, and leave out columns that do not matter:

```php
->watching(Payment::class, Shipment::class)
->ignoring('note', 'last_seen_at')
```

A table that a call writes to but that is not watched is listed in the coverage notes.

## Rules

A rule takes a `State`. It reads the rows of the watched tables and the fake calls. When a rule breaks, the failure prints the shortest path to the break.

```php
// must never happen
->toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1)

// one row by its key
->toNever(fn (State $state) => $state->row(Order::class, 1)->refunded_cents > $state->row(Order::class, 1)->amount_cents)

// with two State parameters, compares each step with the one before
->toNever(fn (State $before, State $after) => $after->row(Order::class, 1)->total < $before->row(Order::class, 1)->total)

// must be true on every step, given the state before and after it
->onEveryStep(fn (State $before, State $after) => $before->row(Order::class, 1)->status !== 'shipped' || $after->row(Order::class, 1)->status === 'shipped')

// must be true at the end of every path
->toEndUp(fn (State $state) => in_array($state->row(Order::class, 1)->status, ['paid', 'cancelled'], true))

// once this is true, that must follow
->whenever(fn (State $state) => $state->row(Order::class, 1)->status === 'paid')->toEndUp(fn (State $state) => $state->row(Order::class, 1)->shipped_at !== null)

// there is always a call that is allowed, except in a final state
->toNeverStall(unless: fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled')

// the bug must exist (for regression tests and teaching)
->not->toNever(fn (State $state) => $state->row(Wallet::class, 1)->balance < 0)
```

`row($model, $id)` returns the model or `null`. `rows($model)` returns a collection. Both return real models of the class you pass, so your editor and PHPStan know the properties. A model is read from the database when a rule first asks for it, and it cannot lazy load a relation: watch the table and read it with `rows()`. A model that is not watched throws and says to add `watching()`.

`State` also gives:

```php
$state->calls(PaymentGateway::class, 'refund')                         // how often the fake was called
$state->calls(PaymentGateway::class, 'charge', returned: 'declined')   // calls that returned this outcome
$state->calls(PaymentGateway::class, 'charge', returned: TimeoutException::class)  // calls that threw it
$state->queue()                                                        // jobs not run yet, needs withQueue()
$state->now()                                                          // the explored clock, needs atTimes() or withQueue()
```

`calls()` counts every call so far on the path, including calls of requests in a race that have not committed yet: the money moved. It throws for a class you did not fake. Counting calls makes two paths that differ only in how often a fake was called two separate states, so the search grows.

The examples use an order that goes pending, then paid, then shipped.

| Method | What it means | Fails when | Example |
|--------|---------------|------------|---------|
| `toNever(c)` | `c` is never true, on any path. | A path reaches a state where `c` is true. | An order is never shipped before it is paid. |
| `onEveryStep(c)` | `c` gets the state before and after each call, and is true for every call. | A call makes `c` false. The trace marks that step. | An order never goes back from shipped. |
| `toEndUp(c)` | Every path that stops ends with `c` true. | A path stops with `c` false. | Every order ends paid or cancelled. |
| `whenever(p)->toEndUp(q)` | Once `p` is true, every path that stops ends with `q` true. | A path reaches `p`, then stops with `q` false. | A paid order ends shipped. |
| `toNeverStall(unless: c)` | There is always a next call, except where `c` is true. | A path reaches a state with no allowed call, and `c` is false. | Only a cancelled order may have nothing left to do. |
| `toEventually(c)` | On every path, `c` becomes true at some point. | A path stops or loops forever before `c` is true. | The order is shipped in the end. |
| `whenever(p)->toEventually(q)` | Each time `p` is true, `q` becomes true later. | A path reaches `p`, then never reaches `q`. | Every paid order is shipped later. |
| `toAlwaysEventually(c)` | `c` keeps becoming true again, with no end. | A path reaches a point after which `c` is never true again. | The shop can take a new order again and again. |
| `toEventuallyAlways(c)` | `c` becomes true, then stays true for good. | A path never settles with `c` true. | The order ends up shipped and stays shipped. |
| `fairly('m')` | Assumes `m` is called in the end, while it stays possible. | Never by itself. Without it, `toEventually` fails when `m` is simply never called. | The customer can always pay, so they pay in the end. |
| `stronglyFairly('m')` | Like `fairly`, for a call that is possible only now and then. | Never by itself. Use it when `fairly` is not enough. | Paying works only while the gateway is up, and the customer still pays in the end. |
| `->not->toNever(c)` | The bug must exist: some path reaches `c`. | No path reaches `c`. | Prove the old code can ship an unpaid order. |

Liveness rules need a complete run. On a bounded run they fail and say why.

You can chain several rules. They are all checked in one exploration.

`onEveryStep` checks a call that throws an exception from `mayThrow()` too, when the call changed the state. `$before` is a copy taken before the call, so it does not change when the call writes. A row a call deletes is `null` in `$after`: use `row()?->status` in a rule about deletion.

```php
->onEveryStep(fn (State $before, State $after) => $before->row(Order::class, 1)?->status !== 'paid' || $after->row(Order::class, 1) !== null)
```

When a rule breaks, the failure names the app line that made the last write of the failing step. When the step wrote nothing, it names the fake call. Otherwise it names the scenario method.

A path ends when no call is allowed, or when `maxSteps` cuts it in a new state. A path that returns to a state already seen is not an end.

## Liveness

`toNever()` checks that a bad thing never happens. A liveness rule checks that a good thing does happen. A subject can break no rule and still never finish: a retry that loops, a lock that one client never gets, an order that nobody pays.

The table in [Rules](#rules) explains each liveness rule and each fairness call.

```php
// the condition becomes true at some point on every path
->toEventually(fn (State $state) => $state->row(Order::class, 1)->status === 'paid')

// once the first is true, the second becomes true then or later
->whenever(fn (State $state) => $state->row(Order::class, 1)->status === 'placed')->toEventually(fn (State $state) => $state->row(Order::class, 1)->status === 'paid')

// the condition keeps coming back, whatever happens
->toAlwaysEventually(fn (State $state) => $state->row(Lock::class, 1)->holder === null)

// the condition becomes true and then stays true
->toEventuallyAlways(fn (State $state) => $state->row(Job::class, 1)->finished_at !== null)
```

`toEndUp()` looks at the last state of paths that stop. `toEventually()` also looks at paths that never stop, so it finds loops. Use `toEndUp()` for the end state, and `toEventually()` for "this must happen".

### Fairness

A system may simply stop, so without help `toEventually()` fails on every test: nothing forces the next call. Say which calls are guaranteed to happen:

```php
->fairly('pay', 'release')    // if the call stays possible, it happens
->stronglyFairly('grant')     // if the call is possible again and again, it happens
```

`fairly()` fits a call that stays possible until someone takes it. `stronglyFairly()` fits a call that is possible only now and then, such as a lock that is free only between two other clients. Each value of a call counts as its own step: `grant(0)` and `grant(1)` are separate. Name the calls from `canReceive()`, or `runJob` for queued jobs.

```php
it('serves the waiting client', function () {
    expect(LockScenario::class)
        ->canReceive('request')->with([1, 2])
        ->canReceive('grant')->with([1, 2])
        ->canReceive('release')->with([1, 2])
        ->mayThrow(NotAllowed::class)
        ->fairly('request', 'grant', 'release')
        ->toEventually(fn (State $state) => $state->row(Client::class, 1)->served_at !== null);
});
```

```
it serves the waiting client: toEventually not met, after 3 steps, then 3 steps repeat · 18 states

    LockScenario::start()
    1  request(1)    clients#1.state: 'waiting'
    2  request(2)    clients#2.state: 'waiting'
    3  grant(2)      clients#2.state: 'holding', clients#2.served_at: '2026-01-01 09:00:00', locks#1.holder: 2
    then repeats forever:
    4  release(2)    clients#2.state: 'idle', locks#1.holder: null
    5  request(2)    clients#2.state: 'waiting'
    6  grant(2)      clients#2.state: 'holding', locks#1.holder: 2

  toEventually(fn (State $state) => $state->row(Client::class, 1)->served_at !== null) never becomes true on this path.
  grant(1) is possible at some steps of this loop but never taken: declare stronglyFairly('grant') if it is guaranteed to happen whenever it keeps being possible.
```

The report is a shortest path to a loop. The steps after "then repeats forever:" run again and again, and every `fairly()` and `stronglyFairly()` rule still holds in them. When the fault is only that nothing forces a step, the loop is empty and the message says `add fairly(...) if the steps are guaranteed to happen`.

### Complete runs only

A liveness rule needs every state. If `maxSteps` cuts the run, or the run is random, the rule cannot pass: the test fails and says it cannot be decided. Raise `maxSteps()`, or run without `--random`. A loop found in a cut run is still reported, because a loop that exists is a bug in any run.

## Outside services

Fake a service and list its possible outcomes. Each outcome is explored.

```php
->fake(PaymentGateway::class, fn ($fake) => $fake
    ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
```

The fake is bound in the container, so your code gets it wherever it resolves the service, and an action that takes the service in its constructor gets the fake. A rule counts the calls with `$state->calls()`:

```php
->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge', returned: 'ok') > 1)
```

A fake must list every method your code can reach, void ones too: `shouldReceive('send')->mayReturn(null)`.

## Races

Run two requests at the same time. Every order of their queries is tried.

```php
expect(ShopScenario::class)
    ->canReceive('purchase')->concurrently(2)
    ->mayThrow(OutOfStock::class)
    ->watching(Purchase::class)
    ->toNever(fn (State $state) => $state->rows(Purchase::class)->count() > 1);
```

```
it sells the last item once: toNever broken, after 1 step · 2 states

    ShopScenario::start()
    1  purchase() ×2, running at the same time    purchases: 2, products#1.stock: 0  ✗
       #1  select * from products where products.id = 1 limit 1
       #1  select * from products where products.id = 1 limit 1
       #2  select * from products where products.id = 1 limit 1
       #2  select * from products where products.id = 1 limit 1
       #1  update products set stock = 0 where products.id = 1
       #1  insert into purchases (product_id) values (1)
       #2  update products set stock = 0 where products.id = 1
       #2  insert into purchases (product_id) values (1)

    tests/Fixtures/Laravel/Product.php:192

  Rule broken: toNever(fn (State $state) => $state->rows(Purchase::class)->count() > 1)
  Hint: Both requests read products, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
```

To race two different calls, name the other one with `with:`. It needs its own `canReceive()`, and every pair of values from the two `with()` lists is tried.

```php
expect(OrderScenario::class)
    ->canReceive('charge')->concurrently(with: 'cancel')
    ->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled' && $state->row(Order::class, 1)->note === 'paid');
```

A rule can count the fake calls of a race, for example that two refunds never move more money than the order holds. The count includes calls of requests that have not committed yet:

```php
->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'refund') > 1)
```

`lockForUpdate()`, `sharedLock()` and transactions are respected, so a fixed version passes. Deadlocks are reported.

A request sees its own writes and the rows other requests committed. It does not see rows another request wrote and has not committed (read committed). Queries of different requests that touch different tables or different rows by id are tried in one order only, so races stay cheap.

`toNever` and `onEveryStep` also run on the committed rows after each commit in the race, and after each write made outside a transaction, so a state that other requests could see for a moment fails the rule even if a later commit repairs it. `toEndUp` and the liveness rules look at the end of the race only.

As in production, each request gets its own container singletons and runs your call method on its own. `start()` does not run again for each request. Only the database and the fakes are shared. Static properties are shared too: a request that changes one is tried in every order against the others. Every path starts from the statics of your classes as they were before the exploration, and they are put back when it ends.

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

Dispatched jobs do not run at once. Each one becomes a step that can run later, before or after any other call. This finds bugs such as a charge job that runs after the order was cancelled. A rule reads the jobs that have not run yet with `$state->queue()`.

Delays, `afterCommit`, closure jobs, chains, retries (`$tries`) and `failed()` are all supported. A job that throws is retried as a later step up to its `$tries`, then `failed()` runs. `release($delay)`, `fail()`, `delete()` and `attempts()` work as in a Laravel worker: a released job runs again as a later step after its delay, and `failed()` runs when the releases pass `$tries`. A job with no `$tries` and no `failed()` follows the normal rules: listed in `mayThrow()` it is refused, otherwise it is a failure. Laravel only.

## Notifications

A notification on the `database` channel writes a row to `notifications`. Watch `DatabaseNotification` and read the rows with `$state->rows()`. With `withQueue()`, a `ShouldQueue` notification is a job step named `SendQueuedNotifications`, and its row appears when that step runs.

A rule cannot see a sent mail. Fake the mail channel and count its calls:

```php
->fake(MailChannel::class, fn ($fake) => $fake->shouldReceive('send')->mayReturn(null))
->toNever(fn (State $state) => $state->calls(MailChannel::class, 'send') > 1)
```

## Time

```php
->atTimes('09:00', '23:59', '00:00')
```

`now()` takes each of these values at each step. Time only moves forward, so `'23:59'` then `'00:00'` crosses midnight. Use a full date, such as `'2026-01-31 23:59'`, for an exact moment. Needs `nesbot/carbon`. A rule reads the explored clock with `$state->now()`.

## Subjects with a constructor (old style)

Before scenarios, the subject was an object built for each path, and a rule got that object. It still works, and it is the way to test a plain PHP class without Laravel.

```php
expect(Wallet::class)                          // built from the class (from the container under Laravel)
expect(Wallet::class)->with(currency: 'MUR')   // with constructor arguments
expect(new Wallet(limit: 20))                  // from an instance
expect(Order::factory()->pending())            // from an Eloquent factory
```

`with()` before `canReceive()` sets the constructor arguments. After `canReceive()` it sets the call values. A rule takes the subject instead of `State`, and a subject with a method that reads the state gives the rule what it needs:

```php
->toNever(fn (Order $o) => $o->payments()->count() > 1)
->toNever(fn (Wallet $before, Wallet $after) => $after->balance() < $before->balance())
->onEveryStep(fn (Order $before, Order $after) => $before->status !== 'shipped' || $after->status === 'shipped')
```

An Eloquent subject is its own table, and `$before` holds the row's columns only: read relations through `$after`. A rule that takes `State` works with an old-style subject on Laravel too. Subject rules and `State` rules can share one chain. A rule whose first parameter is a scenario class gets the scenario object.

An old-style subject can stub a helper on itself, such as an exchange rate:

```php
expect(Invoice::class)
    ->shouldReceive('fetchRate')->mayReturn(1.0, 1.2)
    ->canReceive('finalize')
```

The subject is built again for each request of a race, so its constructor must find or reuse rows, and a race rule must read the database through a getter. A scenario has neither limit.

An old-style subject keeps the same states as before: fake call counts are not part of its state. Its trace starts with `new Order`, and its failure location is the last fake call.

## Coverage notes

After the run, Pest States lists what a passing test never used:

```
  Coverage notes:
  it never ships a parcel that was not listed
    ⚠ Calls never allowed, always refused: ship()
    ⚠ Fake outcomes never reached: PaymentGateway::charge → 'ok'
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

The same seed walks the same paths. A random run can miss a bug, and its path is not always the shortest. It does not check `toNeverStall()` or liveness rules.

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
    ->in('States');
```

On one test, `->maxSteps()` and `->maxStates()` override the folder values, and `->strict()` turns strict on.

From the command line:

```bash
./vendor/bin/pest tests/States --steps=10   # search deeper for this run
./vendor/bin/pest tests/States --random --seed=42 --walks=1000   # walk random paths
./vendor/bin/pest --exclude-group=states    # skip state tests in fast runs
```

A passing test shows the size of its exploration:

```
✓ it never ships an unpaid parcel 5 states · complete · 0.02s                                                  0.09s
✓ it never ships an unpaid parcel within two steps 3 states · 2 steps (bounded) · 0.01s                        0.01s
```

`complete` means every state the listed calls and values can reach was reached and checked. It stays `complete` with a higher `--steps`. `bounded` means `maxSteps` cut the search: raise `--steps` to look further.

## Limits

- **Only what you list.** Only the calls, values and outcomes you list are explored. `complete` is true for those.
- **Your rules are the check.** A rule you did not write is never checked. Coverage notes show what the rules never reached.
- **Cost.** Time grows with the number of paths. Keep `maxSteps` small, give few values, or use `--random`.
- **Liveness.** A race is one step. A call that leaves the state unchanged still counts as taken, so a retry that changes nothing is a loop. Liveness rules need a complete run.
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
