# Races

Use `concurrently(n)` for code that two requests can run together (stock, balance, a number sequence).

```php
expect(Product::factory()->stocked(1))
    ->canReceive('purchase')->concurrently(2)
    ->mayThrow(OutOfStock::class)
    ->watching(Purchase::class)
    ->toNever(fn (Product $p) => $p->purchases()->count() > 1);
```

```
toNever broken, after 1 step
  1  purchase() ×2, running at the same time    stock: 0, purchases: 2  ✗
     #1  select * from products where products.id = 1 limit 1
     #2  select * from products where products.id = 1 limit 1
     #1  update products set stock = 0 where products.id = 1
     ...
  Hint: Both requests read products, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
```

After the fix (`DB::transaction(fn () => Product::query()->lockForUpdate()->find($id) ...)`) the same test passes. `concurrently(n)` needs at least 2 requests and comes right after `canReceive()`. A race is one step.

## Two different calls

Use `concurrently(with: 'b')` when two different actions touch the same rows: charge against cancel, renew against cancel.

```php
expect(Order::factory()->pending())
    ->canReceive('charge')->concurrently(with: 'cancel')
    ->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toNever(fn (Order $o) => $o->status === 'cancelled' && $o->note === 'paid');
```

```
toNever broken, after 1 step
  1  #1 charge() and #2 cancel(), running at the same time    status: 'cancelled', note: 'paid'  ✗
     #1  select status from orders where orders.id = 1 limit 1
     #2  select note from orders where orders.id = 1 limit 1
     #1  update orders set note = 'paid' where orders.id = 1
     #2  update orders set status = 'cancelled' where orders.id = 1
```

`with:` must name a method that has its own `canReceive()`. It takes its values from that call's `with()` lists, and every pair of values is tried. It is one race of two requests, so it does not take a count. `concurrently(with: 'b')` does not use up the limit of `b`: `b` stays a normal step.

What is checked:

- `toNever` and `onEveryStep` run on the committed rows after each commit, and after each write made outside a transaction.
- Uncommitted writes are not seen by the other requests (read committed). They are not checked either.
- `toEndUp` and liveness rules look at the end of the race only.
- Locks, `lockForUpdate()`, `sharedLock()`, transactions and deadlocks are modelled.

So two writes outside a transaction can fail a rule that one transaction passes:

```php
expect(Order::factory()->pending())
    ->canReceive('shipThenMarkPaid')->concurrently(2)->once()
    ->toNever(fn (Order $o) => $o->status === 'shipped' && $o->note !== 'paid');
```

This fails when `shipThenMarkPaid()` writes `status`, then `note`, as two autocommit updates. The fix is to write both in one `DB::transaction()`. The test then passes.

Pick the rule by when the broken state matters:

- `toNever`: no other request may ever see the broken state. It is checked at every commit inside the race, so a rule that spans several separate autocommit writes fires between them.
- `toEndUp`: the rule only has to hold once the work is done. It is checked at the end of the race.

```php
->canReceive('shipThenMarkPaid')->concurrently(2)->once()
->toEndUp(fn (Order $o) => $o->status !== 'shipped' || $o->note === 'paid');
```

The same test with `toNever` fails between the two writes. A rule on a wrapper in a race must call a getter that reads the database: each request has its own copy of the wrapper, so its public properties do not show what the other request wrote.

Each request gets its own copy of the subject and its own container singletons. Only the database, the fakes and static properties are shared.

The constructor runs again for every request. Mistake: a constructor that creates a row, so each request works on its own row and never touches the same one: the test passes and proves nothing. Fix: find or reuse the row.

```php
public function __construct()
{
    $this->order = Order::query()->firstOrCreate(['id' => 1], ['status' => 'pending']);
}
```

Both requests now pay order 1, and a missing lock fails the rule.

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
