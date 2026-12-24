<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\InsufficientFunds;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Client;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\LockScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Parcel;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\ParcelScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Pay\OrderScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Race\OrderScenario as RaceOrderScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Race\ShopScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Till;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\TillScenario;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Support\Facades\DB;

function trimmedLines(string $message): string
{
    return implode("\n", array_map('trim', explode("\n", $message)));
}

it('never charges twice', function () {
    $message = explorationFailure(fn () => expect(OrderScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake
            ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1));

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it never charges twice: toNever broken, after 2 steps · 8 states

        OrderScenario::start()
        1  pay(100)    PaymentGateway::charge → TimeoutException  payments: 1, orders#1.status: 'unknown'
        2  retry(100)  PaymentGateway::charge → 'ok'              payments: 2, orders#1.status: 'paid'     ✗

        tests/Fixtures/Scenario/Docs/Pay/PayOrder.php:33

        Rule broken: toNever(fn (State $state) => $state->rows(Payment::class)->count() > 1)
        Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.
        TXT);
});

it('never calls the gateway twice', function () {
    $message = explorationFailure(fn () => expect(OrderScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake
            ->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1));

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it never calls the gateway twice: toNever broken, after 2 steps · 7 states

        OrderScenario::start()
        1  pay(100)    PaymentGateway::charge → TimeoutException  orders#1.status: 'unknown'
        2  retry(100)  PaymentGateway::charge → 'ok'              orders#1.status: 'paid'     ✗

        tests/Fixtures/Scenario/Docs/Pay/PayOrder.php:33

        Rule broken: toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1)
        Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.
        TXT);
});

it('serves the waiting client', function () {
    $message = explorationFailure(fn () => expect(LockScenario::class)
        ->canReceive('request')->with([1, 2])
        ->canReceive('grant')->with([1, 2])
        ->canReceive('release')->with([1, 2])
        ->mayThrow(NotAllowed::class)
        ->fairly('request', 'grant', 'release')
        ->toEventually(fn (State $state) => $state->row(Client::class, 1)->served_at !== null));

    expect(trimmedLines($message))->toBe(<<<'TXT'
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
        TXT);
});

it('never overdraws the till', function () {
    $message = explorationFailure(fn () => expect(TillScenario::class)
        ->canReceive('withdraw')->with([4, 20])
        ->mayThrow(InsufficientFunds::class)
        ->toNever(fn (State $state) => $state->row(Till::class, 1)->balance < 0));

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it never overdraws the till: toNever broken, after 1 step · 2 states

        TillScenario::start()
        1  withdraw(20)    tills#1.balance: -10  ✗

        tests/Fixtures/Scenario/Docs/TillScenario.php:20

        Rule broken: toNever(fn (State $state) => $state->row(Till::class, 1)->balance < 0)
        TXT);
});

it('never gets stuck', function () {
    $message = explorationFailure(fn () => expect(ParcelScenario::class)
        ->canReceive('pay')
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall());

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it never gets stuck: toNeverStall: stuck, after 1 step · 5 states

        ParcelScenario::start()
        1  cancel()    parcels#1.status: 'cancelled'

        In this state pay(), ship() and cancel() all throw. The subject cannot move forward.
        TXT);
});

it('ships or cancels the parcel in the end', function () {
    $message = explorationFailure(fn () => expect(ParcelScenario::class)
        ->canReceive('pay')
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)));

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it ships or cancels the parcel in the end: toEventually not met, after 0 steps, then it can stop · 5 states

        ParcelScenario::start()
        then repeats forever:
        (no step: nothing makes the system move)

        toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)) never becomes true on this path.
        Nothing forces the next step, so the system can stop here: add fairly('pay', 'cancel') if the steps are guaranteed to happen.
        TXT);
});

it('ships or cancels the parcel within one step', function () {
    $message = explorationFailure(fn () => expect(ParcelScenario::class)
        ->canReceive('pay')
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(1)
        ->fairly('pay', 'ship', 'cancel')
        ->toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)));

    expect(trimmedLines($message))->toBe(<<<'TXT'
        it ships or cancels the parcel within one step: toEventually cannot be decided, 1 state

        maxSteps 1 cut the exploration short, so toEventually(fn (State $state) => in_array($state->row(Parcel::class, 1)->status, ['shipped', 'cancelled'], true)) cannot be decided. A liveness rule needs every state. Raise maxSteps().
        TXT);
});

it('sells the last item once', function () {
    $message = explorationFailure(fn () => expect(ShopScenario::class)
        ->canReceive('purchase')->concurrently(2)
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class)
        ->toNever(fn (State $state) => $state->rows(Purchase::class)->count() > 1));

    expect(trimmedLines($message))
        ->toContain(<<<'TXT'
        it sells the last item once: toNever broken, after 1 step · 2 states
        TXT)
        ->toContain(<<<'TXT'
        ShopScenario::start()
        TXT)
        ->toContain(<<<'TXT'
        1  purchase() ×2, running at the same time    purchases: 2, products#1.stock: 0  ✗
        TXT)
        ->toContain(<<<'TXT'
        tests/Fixtures/Laravel/Product.php:192
        TXT)
        ->toContain(<<<'TXT'
        Rule broken: toNever(fn (State $state) => $state->rows(Purchase::class)->count() > 1)
        TXT)
        ->toContain(<<<'TXT'
        Hint: Both requests read products, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
        TXT);

    DB::connection()->getDriverName() === 'sqlite' && expect(trimmedLines($message))->toContain(<<<'TXT'
        #1  select * from products where products.id = 1 limit 1
        #1  select * from products where products.id = 1 limit 1
        #2  select * from products where products.id = 1 limit 1
        #2  select * from products where products.id = 1 limit 1
        #1  update products set stock = 0 where products.id = 1
        #1  insert into purchases (product_id) values (1)
        #2  update products set stock = 0 where products.id = 1
        #2  insert into purchases (product_id) values (1)
        TXT);
});

it('never cancels a paid order', function () {
    $message = explorationFailure(fn () => expect(RaceOrderScenario::class)
        ->canReceive('charge')->concurrently(with: 'cancel')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled' && $state->row(Order::class, 1)->note === 'paid'));

    expect(trimmedLines($message))
        ->toContain(<<<'TXT'
        it never cancels a paid order: toNever broken, after 1 step · 3 states
        TXT)
        ->toContain(<<<'TXT'
        OrderScenario::start()
        TXT)
        ->toContain(<<<'TXT'
        1  #1 charge() and #2 cancel(), running at the same time    orders#1.status: 'cancelled', orders#1.note: 'paid'  ✗
        TXT)
        ->toContain(<<<'TXT'
        tests/Fixtures/Laravel/Order.php:363
        TXT)
        ->toContain(<<<'TXT'
        Rule broken: toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'cancelled' && $state->row(Order::class, 1)->note === 'paid')
        TXT)
        ->toContain(<<<'TXT'
        Hint: Both requests read orders, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().
        TXT);

    DB::connection()->getDriverName() === 'sqlite' && expect(trimmedLines($message))->toContain(<<<'TXT'
        #1  select * from orders where orders.id = 1 limit 1
        #1  select status from orders where orders.id = 1 limit 1
        #2  select * from orders where orders.id = 1 limit 1
        #2  select note from orders where orders.id = 1 limit 1
        #1  update orders set note = 'paid' where orders.id = 1
        #2  update orders set status = 'cancelled' where orders.id = 1
        TXT);
});
