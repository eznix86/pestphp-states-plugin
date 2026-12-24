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

A scenario needs Laravel and a database. Plain PHP classes work without Laravel in the old style (see the end of this skill), and each class under test must be autoloadable.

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

## Build the subject: a scenario

Write a class that implements `Scenario`. `start()` makes the rows. Each other public method is one call the explorer may make, and it calls your real code.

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

- `start()` runs once on every path, before the first call. It takes no arguments, and `canReceive('start')` throws. It does not run again for the requests of a race.
- Actions and services work directly: inject the action as a parameter of the call method. The container builds the leading parameters. `with()` fills the last ones (`$cents`).
- The tables `start()` writes to are watched without `watching()`.
- The scenario has no constructor, no getters and no copy of your logic. Rules read the rows through `State`, so do not add getters for them.
- Use a fixed id in `start()` (`'id' => 1`) so the call methods can find the row.

Mistake: a call method holds a business rule that the real code should hold. Fix: the method only calls your action or service, and the rule stays in the app.

Mistake: `with()` before `canReceive()` on a scenario throws, because `start()` takes no arguments. Fix: put `with()` after `canReceive()`.

## Calls

```php
expect(WalletScenario::class)
    ->canReceive('deposit')->with([1, 5])               // try each value
    ->canReceive('withdraw')->with([1])->atMost()->times(2)  // 0 to 2 times
    ->toNever(fn (State $state) => $state->row(Wallet::class, 1)->balance > 6);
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
expect(WalletScenario::class)
    ->canReceive('deposit')->with([5])
    ->canReceive('withdraw')->with([5, 10])
    ->mayThrow(InsufficientFunds::class)
    ->toNever(fn (State $state) => $state->row(Wallet::class, 1)->balance < 0);
```

Any exception not listed fails the test as "unexpected exception". Mistake: leaving out `mayThrow()` for the guard exception. Fix: list the exact exception class your guard throws. Do not list `Exception` or `Throwable` to silence a real bug.

A refused call that changed state is still checked. Here `withdraw` lowers the balance and then throws, so the rule sees the bad state even though the call was refused:

```php
expect(TillScenario::class)
    ->canReceive('withdraw')->with([4, 20])
    ->mayThrow(InsufficientFunds::class)
    ->toNever(fn (State $state) => $state->row(Till::class, 1)->balance < 0);
```

```
it never overdraws the till: toNever broken, after 1 step · 2 states

    TillScenario::start()
    1  withdraw(20)    tills#1.balance: -10  ✗

    tests/Fixtures/Scenario/Docs/TillScenario.php:20

  Rule broken: toNever(fn (State $state) => $state->row(Till::class, 1)->balance < 0)
```

Fix for that bug: check before you change state, or roll back.

## Fake an outside service: fake, mayReturn

Use it when the code calls a gateway, an API or a mailer. List every outcome the real service can give. A thrown outcome is a `new` exception object.

```php
expect(OrderScenario::class)
    ->fake(PaymentGateway::class, fn ($fake) => $fake
        ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
    ->canReceive('pay')->with([100])->once()
    ->canReceive('retry')->with([100])->once()
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1);
```

```
it never calls the gateway twice: toNever broken, after 2 steps · 7 states

    OrderScenario::start()
    1  pay(100)    PaymentGateway::charge → TimeoutException  orders#1.status: 'unknown'
    2  retry(100)  PaymentGateway::charge → 'ok'              orders#1.status: 'paid'     ✗

    tests/Fixtures/Scenario/Docs/Pay/PayOrder.php:33

  Rule broken: toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1)
  Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.
```

The fake is bound in the container, so an action that takes the service in its constructor gets the fake. A fake must end with `mayReturn()`, or the test throws "has no outcomes". It must also list every method the code can reach, void ones too (`shouldReceive('send')->mayReturn(null)`). Mistake: leaving `send()` out. Fix: add it, or the call fails as `Received Mockery_0_..._Mailer::send(), but no expectations were specified`. Add the timeout outcome: the bug above only shows when the fake can time out.

A rule counts the fake calls with `State`:

```php
$state->calls(PaymentGateway::class, 'charge')                                    // all calls so far on the path
$state->calls(PaymentGateway::class, 'charge', returned: 'declined')              // calls that returned this outcome
$state->calls(PaymentGateway::class, 'charge', returned: TimeoutException::class) // calls that threw it
```

`calls()` throws for a class that is not faked. In a race it counts the calls of requests that have not committed yet. Use it for money that moved: two refunds that both reached the gateway are a bug even when the rows look right. Counting calls separates paths that differ only in how often a fake was called, so the search grows: give the fake few outcomes.

Mistake: `fake(PaymentGateway::class, 'gatewayThatMayFail')` or an array as the second argument throws a `TypeError`. Fix: pass a closure, `fn ($fake) => gatewayThatMayFail($fake)`.

## Notifications

- `database` channel: the notification writes a row to `notifications`. Add `->watching(DatabaseNotification::class)` and read `$state->rows(DatabaseNotification::class)`.
- Queued (`ShouldQueue`): add `->withQueue()`. The send is a job step named `SendQueuedNotifications`, and the row appears when that step runs. `$state->queue()` shows it before.
- `mail` channel: a rule cannot see a sent mail. Fake the channel and count its calls with `$state->calls()`. `MailChannel` is `Illuminate\Notifications\Channels\MailChannel`.

```php
->fake(MailChannel::class, fn ($fake) => $fake->shouldReceive('send')->mayReturn(null))
->toNever(fn (State $state) => $state->calls(MailChannel::class, 'send') > 1)
```

## State that counts: watching, ignoring

The tables `start()` writes to are the state, without `watching()`. Add the tables a rule reads that `start()` does not write, and drop columns that only add noise:

```php
->watching(Payment::class, Shipment::class)
->ignoring('note', 'last_seen_at')
```

A rule that reads a model whose table is not watched throws and says `Add watching(Payment::class)`. A call that writes to an unwatched table adds the coverage note "Calls write to tables that are not part of the state: payments. Add watching(...) so rules see those changes." `strict()` fails on it.

Mistake: a free text column with many values blows up the search. Fix: `ignoring()` it. Three values of `note` give 4 states, and `ignoring('note')` gives 1.

## Rules

Several rules in one chain are checked in one exploration. A rule takes a `State`:

```php
$state->row(Order::class, 1)       // the model, or null
$state->rows(Payment::class)       // a collection of the models
$state->calls(PaymentGateway::class, 'refund')   // fake calls so far
$state->queue()                    // jobs not run yet, needs withQueue()
$state->now()                      // the explored clock, needs atTimes() or withQueue()
```

`row()` and `rows()` return real models of the class you pass, so the editor and PHPStan know the properties. They read the database when a rule first asks, and a model cannot lazy load a relation: watch the related table and read it with `rows()`. Reading a model whose table is not watched throws.

### toNever, and proving a bug exists

`toNever(c)` fails when a path reaches a state where `c` is true. Use it for "must never happen".

```php
expect(ParcelScenario::class)
    ->canReceive('pay')->canReceive('ship')->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (State $state) => $state->row(Parcel::class, 1)->shipped_at !== null && $state->row(Parcel::class, 1)->paid_at === null);
```

A closure with two `State` parameters compares each step with the one before: `fn (State $before, State $after) => $after->row(Wallet::class, 1)->balance < $before->row(Wallet::class, 1)->balance`.

`->not->toNever(c)` passes only when some path reaches `c`. Use it to keep a regression test for a known bug, or to teach. When the bug is fixed the test fails with "Remove not-> if the bug is fixed". Only `not->toNever()` exists. `not->toEndUp()` throws.

```php
expect(WalletScenario::class)
    ->canReceive('deposit')->with([5])
    ->canReceive('withdraw')->with([5, 10])
    ->not->toNever(fn (State $state) => $state->row(Wallet::class, 1)->balance < 0);
```

### onEveryStep

`onEveryStep(fn ($before, $after) => bool)` must be true for every call. Return `true` when the step is allowed. Use it for rules about a change: "a shipped parcel stays shipped", "the total never drops".

```php
->onEveryStep(fn (State $before, State $after) => $before->row(Parcel::class, 1)->shipped_at === null || $after->row(Parcel::class, 1)->shipped_at !== null)
```

It needs two parameters, or it throws. It also checks a refused call that changed the state. `$before` is a copy taken before the call, so it does not change when the call writes. A row that a call deletes is `null` in `$after`: use `row()?->status` in a rule about deletion. A failing step is marked `<- this step`.

### toEndUp, whenever()->toEndUp, toNeverStall

```php
->toEndUp(fn (State $s) => in_array($s->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true))
->whenever(fn (State $s) => $s->row(Parcel::class, 1)->paid_at !== null)->toEndUp(fn (State $s) => in_array($s->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true))
->toNeverStall(unless: fn (State $s) => in_array($s->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true))
```

- `toEndUp(c)`: `c` is true where every path stops. A path stops when no call is allowed or `maxSteps` cuts it.
- `whenever(p)->toEndUp(q)`: once `p` was true, paths end with `q` true.
- `toNeverStall(unless:)`: some call is always allowed, except in final states where `unless` is true. Without `unless`, every final state fails:

```
it never gets stuck: toNeverStall: stuck, after 1 step · 5 states

    ParcelScenario::start()
    1  cancel()    parcels#1.status: 'cancelled'

  In this state pay(), ship() and cancel() all throw. The subject cannot move forward.
```

Mistake: `toNeverStall()` with no `unless` on a workflow that has final states. Fix: name the final states in `unless:`. A random run does not check `toNeverStall()`.

## Liveness: toEventually and fairness

Read `references/liveness.md` before you write `toEventually`, `whenever()->toEventually`, `toAlwaysEventually`, `toEventuallyAlways`, `fairly` or `stronglyFairly`. Without `fairly()` these rules fail on every test because nothing forces the next call. On a run cut by `maxSteps` or a `--random` run they say "cannot be decided".

## Races

Read `references/races.md` before you write `concurrently(n)` or `onConnection()`. It shows the lost-update test, what is checked after each commit, what the simulated backend refuses, and when to use a real database.

## Crashes, queues, time

- `->mayCrash()`: the process may die before any query. Uncommitted work is lost. Finds half-done work (debit without credit).
- `->withQueue()`: dispatched jobs become steps that run later, before or after any other call. Finds a charge job that runs after a cancel. A rule reads the jobs that have not run yet with `$state->queue()`. A job that throws is retried as a later step up to its `$tries`, then `failed()` runs. `release($delay)`, `fail()`, `delete()` and `attempts()` are modelled as in a Laravel worker: keep them in the job. A released job runs again as a later step, and `failed()` runs when the releases pass `$tries`. A job with no `$tries` and no `failed()` follows the normal rules: listed in `mayThrow()` it is refused, otherwise it is a failure. Laravel only.
- `->atTimes('09:00', '23:59', '00:00')`: `now()` takes each value at each step, forward only. Needs `nesbot/carbon`. A rule reads the explored clock with `$state->now()`.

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
it never charges twice: toNever broken, after 2 steps · 8 states

    OrderScenario::start()
    1  pay(100)    PaymentGateway::charge → TimeoutException  payments: 1, orders#1.status: 'unknown'
    2  retry(100)  PaymentGateway::charge → 'ok'              payments: 2, orders#1.status: 'paid'     ✗

    tests/Fixtures/Scenario/Docs/Pay/PayOrder.php:33

  Rule broken: toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1)
  Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.
```

- The path is the shortest one that breaks the rule. Read it top to bottom.
- `✗` marks the step that broke the rule. `<- this step` marks the step in an `onEveryStep` failure.
- Each line shows the fake outcome and the state change.
- The file line is the app line that made the last write of the failing step. When the step wrote nothing, it is the fake call. Otherwise it is the scenario method. `Hint:` gives the likely fix.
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
| A gateway was called too often | `$state->calls(Gateway::class, 'm') > n` |
| Two requests at the same time | `canReceive('m')->concurrently(2)` |
| Two different requests at the same time | `canReceive('a')->concurrently(with: 'b')` |
| Real database locks | `onConnection('mysql')` |
| A crash in the middle | `mayCrash()` |
| A job that runs late | `withQueue()` |
| A big search | `maxSteps()`, fewer values, or `--random` |
| One input, one output | A plain Pest test |

## Subjects with a constructor (old style)

Use the old style for a plain PHP class without Laravel, or when a test already uses it. The subject is an object built for each path, and a rule takes that object instead of `State`.

```php
expect(Wallet::class)->with(guarded: true)     // constructor arguments
expect(new Wallet(20))                         // an instance
expect(Order::factory()->pending())            // an Eloquent factory
    ->canReceive('withdraw')->with([5])
    ->toNever(fn (Wallet $w) => $w->balance() < 0);
```

- `with()` before `canReceive()` sets the constructor arguments. After `canReceive()` it sets the call values.
- A rule reads state the subject exposes, so add a getter (`balance()`, `isPaid()`).
- A rule that takes `State` also works on Laravel. A rule whose first parameter is a scenario class gets the scenario object.
- On Laravel, an Eloquent factory subject is its own table. `$before` holds the row's columns, so read relations through `$after`.
- A plain class that wraps services has no row of its own. Watch the tables the rules read with `watching(Model::class)`, and keep each value that `onEveryStep` compares in a public property.
- In a race each request builds its own copy, so the constructor must find or reuse the same rows, and a `toNever` rule must call a getter that reads the database.
- Fake call counts are not part of its state. The trace starts with `new Wallet`, and the failure location is the last fake call.
