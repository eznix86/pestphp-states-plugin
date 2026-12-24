# Rules that need time: liveness

Use them for "this must happen" (the order is shipped in the end, a lock is granted). A safety rule cannot find a loop that never finishes.

| Rule | Meaning |
|------|---------|
| `toEventually(c)` | On every path, `c` becomes true. |
| `whenever(p)->toEventually(q)` | Each time `p` is true, `q` becomes true then or later. |
| `toAlwaysEventually(c)` | `c` keeps becoming true, again and again. |
| `toEventuallyAlways(c)` | `c` becomes true and then stays true. |

Without fairness, nothing forces the next call, so the system may stop and every liveness rule fails:

```php
expect(ParcelScenario::class)
    ->canReceive('pay')->canReceive('ship')->canReceive('cancel')
    ->mayThrow(NotAllowed::class)
    ->toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true));
```

```
it ships or cancels the parcel in the end: toEventually not met, after 0 steps, then it can stop · 5 states

    ParcelScenario::start()
    then repeats forever:
      (no step: nothing makes the system move)

  toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)) never becomes true on this path.
  Nothing forces the next step, so the system can stop here: add fairly('pay', 'cancel') if the steps are guaranteed to happen.
```

Say which calls are guaranteed to happen:

```php
->fairly('pay', 'ship', 'cancel')
->toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true))
```

- `fairly('m')`: if `m` stays possible, it happens. Use it for a call that waits until someone takes it (the customer pays).
- `stronglyFairly('m')`: if `m` is possible again and again, it happens. Use it for a call that is possible only now and then, such as a lock that is free between two other clients. Use it when `fairly` still gives a loop.

Each value counts as its own step: `grant(0)` and `grant(1)` are separate. Name the calls from `canReceive()`, or `runJob` for queued jobs. `fairly()` without a liveness rule throws.

`whenever(p)->toEventually(q)` with `fairly('ship')`:

```php
->fairly('ship')
->whenever(fn (State $state) => $state->row(Parcel::class, 1)->paid_at !== null)->toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true))
```

A failure is a shortest path to a loop. The steps after `then repeats forever:` run again and again. If the report says a call is "possible at some steps of this loop but never taken", declare `stronglyFairly()` for it, but only if the real system guarantees that.

Do not make a fairness assumption you cannot defend. `fairly('cancel')` says the customer always cancels in the end. That hides the bug of an order that waits forever.

## "cannot be decided"

A liveness rule needs every state. On a run cut by `maxSteps`, or on a `--random` run, it cannot pass:

```
it ships or cancels the parcel within one step: toEventually cannot be decided, 1 state

  maxSteps 1 cut the exploration short, so toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)) cannot be decided. A liveness rule needs every state. Raise maxSteps().
```

Fix: cap the calls so every path ends inside `maxSteps`: `->canReceive('retry')->atMost()->times(2)` (or `->once()`). The cap turns "cannot be decided" into a result. Or raise `maxSteps()`, or run without `--random`. A loop found in a cut run is still reported.
