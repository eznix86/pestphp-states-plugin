<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;

function ordersState(?Closure &$reads = null): State
{
    $reads = null;
    $calls = 0;
    $reads = function () use (&$calls): int {
        return $calls;
    };

    return new State(['orders'], function (string $table) use (&$calls): array {
        $calls++;

        return [['id' => 1, 'status' => 'pending', 'note' => ''], ['id' => 2, 'status' => 'paid', 'note' => 'x']];
    });
}

it('finds a row by its key and returns null for a missing one', function () {
    $state = ordersState();

    expect($state->row(Order::class, 2)->status)->toBe('paid')
        ->and($state->row(Order::class, '1')->status)->toBe('pending')
        ->and($state->row(Order::class, 3))->toBeNull();
});

it('hydrates real models that exist and cannot lazy load', function () {
    $order = ordersState()->row(Order::class, 1);

    expect($order)->toBeInstanceOf(Order::class)->and($order->exists)->toBeTrue()->and($order->preventsLazyLoading)->toBeTrue();
});

it('lists every row of a watched model', function () {
    expect(ordersState()->rows(Order::class)->pluck('status')->all())->toBe(['pending', 'paid']);
});

it('reads a table once however many rules ask', function () {
    $state = ordersState($reads);

    $state->row(Order::class, 1);
    $state->rows(Order::class);
    $state->row(Order::class, 2);

    expect($reads())->toBe(1);
});

it('reads nothing until a rule asks', function () {
    ordersState($reads);

    expect($reads())->toBe(0);
});

it('freezes the rows when it is built', function () {
    $rows = [['id' => 1, 'status' => 'pending', 'note' => '']];
    $state = State::frozen(['orders'], function (string $table) use (&$rows): array {
        return $rows;
    });
    $rows = [];

    expect($state->row(Order::class, 1)->status)->toBe('pending');
});

it('names watching() when a model is not watched', function () {
    expect(fn () => ordersState()->row(Payment::class, 1))
        ->toThrow(LogicException::class, 'Add watching('.Payment::class.'::class).');
});
