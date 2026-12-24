# Races

Use `concurrently(n)` for code that two requests can run together (stock, balance, a number sequence).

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

After the fix (`DB::transaction(fn () => Product::query()->lockForUpdate()->find($id) ...)`) the same test passes. `concurrently(n)` needs at least 2 requests and comes right after `canReceive()`. A race is one step.

## Two different calls

Use `concurrently(with: 'b')` when two different actions touch the same rows: charge against cancel, renew against cancel.

```php
expect(OrderScenario::class)
    ->canReceive('charge')->concurrently(with: 'cancel')
    ->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled' && $state->row(Order::class, 1)->note === 'paid');
```

```
it never cancels a paid order: toNever broken, after 1 step · 3 states

    OrderScenario::start()
    1  #1 charge() and #2 cancel(), running at the same time    orders#1.status: 'cancelled', orders#1.note: 'paid'  ✗
       #1  select * from orders where orders.id = 1 limit 1
       #1  select status from orders where orders.id = 1 limit 1
       #2  select * from orders where orders.id = 1 limit 1
       #2  select note from orders where orders.id = 1 limit 1
       #1  update orders set note = 'paid' where orders.id = 1
       #2  update orders set status = 'cancelled' where orders.id = 1

    tests/Fixtures/Laravel/Order.php:363

  Rule broken: toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled' && $state->row(Order::class, 1)->note === 'paid')
  Hint: Both requests read orders, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
```

`with:` must name a method that has its own `canReceive()`. It takes its values from that call's `with()` lists, and every pair of values is tried. It is one race of two requests, so it does not take a count. `concurrently(with: 'b')` does not use up the limit of `b`: `b` stays a normal step.

What is checked:

- `toNever` and `onEveryStep` run on the committed rows after each commit, and after each write made outside a transaction.
- Uncommitted writes are not seen by the other requests (read committed). They are not checked either.
- `toEndUp` and liveness rules look at the end of the race only.
- Locks, `lockForUpdate()`, `sharedLock()`, transactions and deadlocks are modelled.

So two writes outside a transaction can fail a rule that one transaction passes:

```php
expect(OrderScenario::class)
    ->canReceive('shipThenMarkPaid')->concurrently(2)->once()
    ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'shipped' && $state->row(Order::class, 1)->note !== 'paid');
```

This fails when `shipThenMarkPaid()` writes `status`, then `note`, as two autocommit updates. The fix is to write both in one `DB::transaction()`. The test then passes.

Pick the rule by when the broken state matters:

- `toNever`: no other request may ever see the broken state. It is checked at every commit inside the race, so a rule that spans several separate autocommit writes fires between them.
- `toEndUp`: the rule only has to hold once the work is done. It is checked at the end of the race.

```php
->canReceive('shipThenMarkPaid')->concurrently(2)->once()
->toEndUp(fn (State $state) => $state->row(Order::class, 1)->status !== 'shipped' || $state->row(Order::class, 1)->note === 'paid');
```

The same test with `toNever` fails between the two writes. A `State` rule reads the committed rows, so it needs no getter.

Each request has its own container singletons and runs your call method on its own. `start()` runs once, before the race, so every request works on the same rows. Only the database, the fakes and static properties are shared.

## Count the calls of a race

`$state->calls()` counts the fake calls of every request, including requests that have not committed yet. Use it when the money moved even though the rows look right. Two refunds that both reach the gateway are a bug even when the second write overwrote the first:

```php
expect(OrderScenario::class)
    ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('refund')->mayReturn(null))
    ->canReceive('refund')->with([3_000, 5_000])->concurrently(2)
    ->mayThrow(InvalidTransition::class, RefundExceedsPayment::class)
    ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'refund') > 1);
```

Without `lockForUpdate()` in the action, both requests read the order before either writes it, both call the gateway, and the rule fails with the query trace. With the lock, the second request waits, sees the refund and is refused.

## What the simulated backend refuses

With `concurrently()`, the simulator needs to track every write. It throws a `LogicException` that names the cause:

- A table with no primary key: `The table [audit_logs] has no primary key`.
- A table with a binary column.
- A write it cannot place, such as a CTE write (`with x as (...) update ...`) when more than one request runs: `writes in a way the simulator cannot track`.

A single request may write to such tables. Fix for the others: use `onConnection()`.

## onConnection: real database

```php
->onConnection('mysql')   // MySQL, MariaDB or PostgreSQL
```

Each request gets its own connection, and the database handles isolation and locks. Use it for repeatable read, gap locks, snapshot errors, or the tables above. It needs a real test database. The explorer empties the watched tables and every table the requests wrote to after each path, and refuses to run when the watched tables already hold data. SQLite cannot do it. An unknown connection name throws `found no database connection named [x]`.
