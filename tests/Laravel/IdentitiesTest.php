<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Identities;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Support\Facades\DB;

const EXPECTED_QUEUE_STATES = 8;

beforeEach(fn () => DB::beginTransaction());

afterEach(fn () => DB::rollBack());

function lastStateCount(): int
{
    return Stats::all()[array_key_last(Stats::all())]['states'];
}

it('counts the same states inside a transaction as outside, whatever the driver does with ids', function () {
    expect(Order::factory()->pending())
        ->canReceive('note')->with(['a', 'b', 'c'])
        ->maxSteps(3)
        ->toNever(fn (Order $order) => $order->status === 'tampered');

    expect(lastStateCount())->toBe(4);

    expect(Order::factory()->pending())
        ->canReceive('cancel')
        ->canReceive('note')->with(['a', 'b'])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(3)
        ->toNever(fn (Order $order) => $order->status === 'tampered');

    expect(lastStateCount())->toBe(6);
});

it('shows the same row numbers in every exploration inside a transaction', function () {
    $explore = fn () => explorationFailure(fn () => expect(Order::factory()->withPayment())
        ->canReceive('refund')
        ->watching(Payment::class)
        ->toNever(fn (Order $order) => $order->payments()->sum('amount') === 0));

    $first = $explore();

    expect($first)->toContain('payments#1.amount: 0')->and($explore())->toBe($first);
});

it('numbers a row by when it first showed up, also in the rows that point to it', function () {
    $identities = new Identities(DB::connection());

    $identities->observe('orders', [['id' => 41], ['id' => 40]]);
    $identities->observe('payments', [['id' => 90, 'order_id' => 41], ['id' => 77, 'order_id' => 40]]);

    expect($identities->normalise('payments', ['id' => 90, 'order_id' => 41, 'amount' => 5]))->toBe(['id' => 2, 'order_id' => 2, 'amount' => 5])
        ->and($identities->normalise('payments', ['id' => 77, 'order_id' => 40, 'amount' => 5]))->toBe(['id' => 1, 'order_id' => 1, 'amount' => 5])
        ->and($identities->normalise('payments', ['id' => 91, 'order_id' => null, 'amount' => 5]))->toBe(['id' => 3, 'order_id' => null, 'amount' => 5]);
});

it('counts the same states for pending jobs that hold ids and models, inside a transaction', function () {
    expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('checkout')->once()
        ->canReceive('note')->with(['a'])->once()
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->maxSteps(4)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1);

    $first = lastStateCount();

    DB::rollBack();
    DB::beginTransaction();

    expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('checkout')->once()
        ->canReceive('note')->with(['a'])->once()
        ->mayThrow(NotAllowed::class)
        ->watching(Payment::class)
        ->maxSteps(4)
        ->toNever(fn (Order $order) => $order->payments()->count() > 1);

    expect($first)->toBe(EXPECTED_QUEUE_STATES)->and(lastStateCount())->toBe(EXPECTED_QUEUE_STATES);
});
