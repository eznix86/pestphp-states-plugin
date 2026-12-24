---
name: pest-states-testing
description: "Pest state tests (eznix86/pestphp-states-plugin) that run real code in every order of calls and print the shortest path to a broken rule. Use it when writing a state or workflow test (order, payment, booking, subscription); when a business rule must hold on every path (never charged twice, never shipped unpaid, never oversold); when two requests can race (stock, balance, lost update, deadlock); when an outside service can fail or time out and the code retries; when something must eventually happen (liveness); or when a file in tests/States or a chain with expect(...)->canReceive(...) is open. Load it before writing such a test, because the wrong order of calls or a missing mayThrow gives a test that passes and proves nothing."
---

# Pest States Testing

Pest States runs your real code in every order of calls and checks rules on every state. A failure prints the shortest path to the bug. This skill says when to use each part and how to read a failure. The full option list is in `vendor/eznix86/pestphp-states-plugin/README.md`.

## Setup

Skip this when `tests/States` and the `states()` line in `tests/Pest.php` already exist.

Requirements: PHP 8.4 or newer, Pest 5 and PHPUnit 13. A fresh Laravel app pins PHPUnit 12, so name `phpunit/phpunit:^13` in the same command:

```bash
composer require --dev phpunit/phpunit:^13 eznix86/pestphp-states-plugin -W
composer config allow-plugins.pestphp/pest-plugin true   # only if Composer asks
vendor/bin/pest --init                                   # only when tests/Pest.php is missing
mkdir tests/States
```

In `tests/Pest.php`. A fresh Laravel app already has a `pest()->extend(TestCase::class)` block for `Feature`: add `'States'` to its `in()` and uncomment its `RefreshDatabase` line, so there is one block:

```php
states()->maxSteps(6)->in('States');   // throws when the folder does not exist

pest()->extend(TestCase::class)        // Laravel: run the folder with your test case and a database
    ->use(RefreshDatabase::class)
    ->in('Feature', 'States');
```

Create a test and run it. Write `--subject` without quotes, as below: quoted, the double backslashes end up in the generated `use` line.

```bash
php artisan make:state-test CheckoutTest --subject=App\\Services\\Checkout
./vendor/bin/pest tests/States
```

Plain PHP classes work without Laravel, but each class under test must be autoloadable.

## When to use it

Use a state test when the bug depends on order, outcome or timing:

- Calls that are valid alone but break together (pay, retry, cancel).
- An outside service that can return `ok`, `declined` or time out.
- Two requests at the same time (stock, balance, unique numbers).
- A rule over all paths: "never", "always ends", "must happen".

Use a plain Pest test when one input gives one output: validation, formatting, a calculation, one happy path, one named error. A state test costs more time and says nothing about code you do not list.

## Before you write

1. Write the rule in one sentence ("an order is never shipped unpaid").
2. List the public calls that can change the subject.
3. Pick the few values that matter (a small amount, a big amount). Few values keep the search small.
4. Put the test in `tests/States` (see Setup).

A chain must end with a rule. A chain with no rule fails with "This exploration has no rules".

## Build the subject

```php
expect(Wallet::class)                          // built from the class (container under Laravel)
expect(Wallet::class)->with(guarded: true)     // constructor arguments
expect(new Wallet(20))                         // an instance
expect(Order::factory()->pending())            // an Eloquent factory
```

Every path starts again from this state. `with()` before `canReceive()` sets constructor arguments. After `canReceive()` it sets call values.

Mistake: a rule reads state the subject never exposes. Fix: add a getter (`balance()`, `isPaid()`) and read it in the rule.

Mistake: the service takes models as arguments (`charge(Order $order)`), so there is nothing to build. Fix: write a wrapper class with one method per call and getters for the rules. Its constructor must find or create the same rows on every path:

```php
final class OrderScenario
{
    public function __construct()
    {
        Order::query()->find(1) ?? Order::factory()->create(['id' => 1]);
    }

    public function charge(): void
    {
        app(OrderService::class)->charge(Order::findOrFail(1));
    }

    public function isPaid(): bool
    {
        return Order::findOrFail(1)->status === 'paid';
    }
}
```

Mistake: `Order::firstOrCreate(['id' => 1], Order::factory()->create()->toArray())` creates a new row on every path, because the argument runs first. Fix: `find(1) ?? factory()->create(['id' => 1])`.

## Calls

```php
expect(Wallet::class)
    ->canReceive('deposit')->with([1, 5])               // try each value
    ->canReceive('withdraw')->with([1])->atMost()->times(2)  // 0 to 2 times
    ->toNever(fn (Wallet $w) => $w->balance() > 6);
```

| Call | Meaning |
|------|---------|
| `canReceive('m')` | The explorer may call `m` at any step. |
| `->with([1, 5], [true, false])` | One list per argument. Every combination is tried. Each list must be non-empty. |
| `->once()`, `->twice()`, `->times(3)` | Exactly that many times on every path. |
| `->atMost()->times(3)` | From 0 to 3 times. `atMost()` must come right after `canReceive()` and be followed by `once()`, `twice()` or `times()`. |

When to use a limit: `once()` for an action that happens one time in real life (the checkout), `atMost()` for a retry. No limit lets `maxSteps` decide.

Mistake: listing every public method. Fix: list only the calls a user or job can reach. More calls and values multiply the paths.

## Refused calls: mayThrow

A call that throws a class listed in `mayThrow()` is refused. The path stops there. It is not a bug.

```php
expect(Wallet::class)->with(guarded: true)
    ->canReceive('deposit')->with([5])
    ->canReceive('withdraw')->with([5, 10])
    ->mayThrow(InsufficientFunds::class)
    ->toNever(fn (Wallet $w) => $w->balance() < 0);
```

Any exception not listed fails the test as "unexpected exception". Mistake: leaving out `mayThrow()` for the guard exception. Fix: list the exact exception class your guard throws. Do not list `Exception` or `Throwable` to silence a real bug.

A refused call that changed state is still checked. Here `withdraw` lowers the balance and then throws, so the rule sees the bad state even though the call was refused:

```php
expect(Till::class)
    ->canReceive('withdraw')->with([4, 20])
    ->mayThrow(InsufficientFunds::class)
    ->toNever(fn (Till $t) => $t->balance() < 0);
```

```
toNever broken, after 1 step
    new Till
    1  withdraw(20)    balance: -10  ✗
```

Fix for that bug: check before you change state, or roll back.

## Fake an outside service: fake, mayReturn

Use it when the code calls a gateway, an API or a mailer. List every outcome the real service can give. A thrown outcome is a `new` exception object.

```php
expect(Checkout::class)
    ->fake(PaymentGateway::class, fn ($fake) => $fake
        ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
    ->canReceive('pay')->with([100])->once()
    ->canReceive('retry')->with([100])->once()
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (Checkout $c) => $c->chargeCount() > 1);
```

```
toNever broken, after 2 steps
  1  pay(100)    PaymentGateway::charge → TimeoutException  status: 'unknown'
  2  retry(100)  PaymentGateway::charge → 'ok'              status: 'paid'  ✗
  Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded.
```

Under Laravel the fake is bound in the container. A fake must end with `mayReturn()`, or the test throws "has no outcomes". It must also list every method the code can reach, void ones too (`shouldReceive('send')->mayReturn(null)`). Mistake: leaving `send()` out. Fix: add it, or the call fails as `Received Mailer::send(), but no expectations were specified`. To stub a method on the subject itself, call `shouldReceive('fetchRate')->mayReturn(1.0, 1.2)` on `expect(...)` directly. Add the timeout outcome: the bug above only shows when the fake can time out.

Mistake: `fake(PaymentGateway::class, 'gatewayThatMayFail')` or an array as the second argument throws a `TypeError`. Fix: pass a closure, `fn ($fake) => gatewayThatMayFail($fake)`.

## State that counts: watching, ignoring

For an Eloquent subject, the subject row is the state. Add the tables a rule reads, and drop columns that only add noise:

```php
->watching(Payment::class, Shipment::class)
->ignoring('note', 'last_seen_at')
```

A plain class that wraps services has no row of its own. Without `watching(Model::class, ...)` its database writes are not part of the state: the printed path shows no table change, and `onEveryStep` gets the same live database for `$before` and `$after`, so a rule like `$after->stored() > $before->stored()` passes silently. Fix: watch the tables the rules read, and keep the values an `onEveryStep` rule compares on public properties of the subject (`public int $paid`). `strict()` fails on the note "Calls write to tables that are not part of the state: payments. Add watching(...) so rules see those changes."

Mistake: an `onEveryStep` rule on a wrapper compares values the wrapper reads live, so `$before` and `$after` match. Fix: keep each compared value in a public property and refresh it after every call, even when the call throws:

```php
public int $payments = 0;

public function charge(): void
{
    try {
        app(OrderService::class)->charge(Order::findOrFail(1));
    } finally {
        $this->payments = Payment::count();
    }
}
```

```php
->onEveryStep(fn (OrderScenario $before, OrderScenario $after) => $after->payments >= $before->payments)
```

In a race each request has its own copy of the wrapper, so a `toNever` rule must call a getter that reads the database, not a property.

Mistake: a rule reads `$order->payments()->count()` but `Payment` is not watched. Fix: add `watching(Payment::class)`. Mistake: a free text column with many values blows up the search. Fix: `ignoring()` it. Three values of `note` give 4 states, and `ignoring('note')` gives 1.

## Rules

Several rules in one chain are checked in one exploration.

### toNever, and proving a bug exists

`toNever(c)` fails when a path reaches a state where `c` is true. Use it for "must never happen".

```php
expect(Parcel::class)
    ->canReceive('pay')->canReceive('ship')->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (Parcel $p) => $p->isShipped() && ! $p->wasPaid());
```

A closure with two parameters compares each step with the one before: `fn (Wallet $before, Wallet $after) => $after->balance() < $before->balance()`.

`->not->toNever(c)` passes only when some path reaches `c`. Use it to keep a regression test for a known bug, or to teach. When the bug is fixed the test fails with "Remove not-> if the bug is fixed". Only `not->toNever()` exists. `not->toEndUp()` throws.

```php
expect(Wallet::class)
    ->canReceive('deposit')->with([5])
    ->canReceive('withdraw')->with([5, 10])
    ->not->toNever(fn (Wallet $w) => $w->balance() < 0);
```

### onEveryStep

`onEveryStep(fn ($before, $after) => bool)` must be true for every call. Return `true` when the step is allowed. Use it for rules about a change: "a shipped parcel stays shipped", "the total never drops".

```php
->onEveryStep(fn (Parcel $before, Parcel $after) => ! $before->isShipped() || $after->isShipped())
```

It needs two parameters, or it throws. It also checks a refused call that changed the subject.

Eloquent rules:

- `$before` holds the row columns only. Reading `$before->payments` throws a lazy loading error. Read relations through `$after`.
- Both are never `null`, except when a call deletes the row. Then `$after` is `null` and `$before` is `null` in later steps. Type them `?Order` and use `?->` only for a rule about deletion:

```php
->onEveryStep(fn (?Order $before, ?Order $after) => $before?->status !== 'paid' || $after !== null)
```

With `Order $before` and a delete, the test dies with a `TypeError`. A failing step is marked `<- this step`.

### toEndUp, whenever()->toEndUp, toNeverStall

```php
->toEndUp(fn (Parcel $p) => $p->isShipped() || $p->isCancelled())
->whenever(fn (Parcel $p) => $p->isPaid())->toEndUp(fn (Parcel $p) => $p->isShipped() || $p->isCancelled())
->toNeverStall(unless: fn (Parcel $p) => $p->isShipped() || $p->isCancelled())
```

- `toEndUp(c)`: `c` is true where every path stops. A path stops when no call is allowed or `maxSteps` cuts it.
- `whenever(p)->toEndUp(q)`: once `p` was true, paths end with `q` true.
- `toNeverStall(unless:)`: some call is always allowed, except in final states where `unless` is true. Without `unless`, every final state fails:

```
toNeverStall: stuck, after 1 step
    1  cancel()    status: 'cancelled'
  In this state pay(), ship() and cancel() all throw. The subject cannot move forward.
```

Mistake: `toNeverStall()` with no `unless` on a workflow that has final states. Fix: name the final states in `unless:`. A random run does not check `toNeverStall()`.

## Liveness: toEventually and fairness

Read `references/liveness.md` before you write `toEventually`, `whenever()->toEventually`, `toAlwaysEventually`, `toEventuallyAlways`, `fairly` or `stronglyFairly`. Without `fairly()` these rules fail on every test because nothing forces the next call. On a run cut by `maxSteps` or a `--random` run they say "cannot be decided".

## Races

Read `references/races.md` before you write `concurrently(n)` or `onConnection()`. It shows the lost-update test, what is checked after each commit, what the simulated backend refuses, and when to use a real database.

## Crashes, queues, time

- `->mayCrash()`: the process may die before any query. Uncommitted work is lost. Finds half-done work (debit without credit).
- `->withQueue()`: dispatched jobs become steps that run later, before or after any other call. Finds a charge job that runs after a cancel. A job that throws is retried as a later step up to its `$tries`, then `failed()` runs. `release($delay)`, `fail()`, `delete()` and `attempts()` are modelled as in a Laravel worker: keep them in the job. A released job runs again as a later step, and `failed()` runs when the releases pass `$tries`. A job with no `$tries` and no `failed()` follows the normal rules: listed in `mayThrow()` it is refused, otherwise it is a failure. Laravel only.
- `->atTimes('09:00', '23:59', '00:00')`: `now()` takes each value at each step, forward only. Needs `nesbot/carbon`.

## Limits and settings

```php
states()->maxSteps(6)->maxStates(100000)->strict()->in('States');   // tests/Pest.php
```

| Setting | Use |
|---------|-----|
| `maxSteps(n)` | Calls per path. Per test it overrides the folder value. `--steps=10` on the CLI. |
| `maxStates(n)` | Stops a search that grows too large. The error says to lower `maxSteps()` or give fewer values. |
| `states()->in('Folder')` | Applies settings to a folder. It throws when the folder is missing. |
| `strict()` | Fails the test on coverage notes (calls always refused, fake outcomes never reached). |
| `--random --seed=42 --walks=1000` | Walks random paths when the full search is too big. |

Mistake: a run is slow or uses a lot of memory. Fix, in this order: lower `maxSteps`, then cap calls with `atMost()->once()`, then give fewer values. A `concurrently()` step has no count limit, so only `maxSteps` bounds it. With `atTimes()`, when the steps outnumber the times the clock moves on to the next day.

Output tells you what was proven: `312 states · complete` means every state reachable from your calls and values was checked. `6 steps (bounded)` means `maxSteps` cut the search, so raise `--steps` to look further. `complete` is true only for what you listed.

A random run can miss a bug, its path may not be the shortest, and it does not check `toNeverStall()` or liveness rules. Repeat a failure with the seed it prints.

Mistake: a test that passes and a rule that never fires. Fix: read the coverage notes, and add a `not->toNever()` test of the same bug on the old code.

## Read a failure

```
toNever broken, after 2 steps · 5 states

  new Order
  1  pay(100)    PaymentGateway::charge → TimeoutException  status: 'unknown', payments: 1
  2  retry(100)  PaymentGateway::charge → 'ok'              status: 'paid', payments: 2  ✗

  app/Models/Order.php:58
```

- The path is the shortest one that breaks the rule. Read it top to bottom.
- `✗` marks the step that broke the rule. `<- this step` marks the step in an `onEveryStep` failure.
- Each line shows the fake outcome and the state change.
- The file line is where the last call ran. `Hint:` gives the likely fix.
- For liveness, the steps after `then repeats forever:` form the loop.
- `unexpected exception` means a call threw a class missing from `mayThrow()`.

Fix the code, not the rule. Weaken a rule only when the rule was wrong.

## I want to check X, use Y

| I want to check | Use |
|-----------------|-----|
| A bad state never happens | `toNever(fn ($s) => bad)` |
| A change never goes the wrong way | `onEveryStep(fn ($before, $after) => ok)` |
| Every path ends in a good state | `toEndUp(...)` |
| After A, the end state is B | `whenever(A)->toEndUp(B)` |
| The workflow never gets stuck | `toNeverStall(unless: final)` |
| Something must happen, not loop | `fairly(...)` and `toEventually(...)` |
| A trigger leads to a result later | `whenever(p)->toEventually(q)` |
| A known bug really exists | `->not->toNever(...)` |
| A gateway may fail or time out | `fake()` with `shouldReceive()->mayReturn(...)` |
| Two requests at the same time | `canReceive('m')->concurrently(2)` |
| Two different requests at the same time | `canReceive('a')->concurrently(with: 'b')` |
| Real database locks | `onConnection('mysql')` |
| A crash in the middle | `mayCrash()` |
| A job that runs late | `withQueue()` |
| A big search | `maxSteps()`, fewer values, or `--random` |
| One input, one output | A plain Pest test |
