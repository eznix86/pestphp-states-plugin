<?php

declare(strict_types=1);

use Carbon\Carbon;
use Eznix86\PestStates\Calls;
use Eznix86\PestStates\Result\FakeCall;
use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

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

function callingState(array $faked, array $history): State
{
    return new State(['orders'], fn (string $table): array => [], new Calls($faked, fn (): array => $history));
}

function chargeCall(mixed $outcome): FakeCall
{
    return new FakeCall(PaymentGateway::class, 'charge', [100, 'k'], $outcome, __FILE__, 1);
}

it('counts the calls of a faked method', function () {
    $state = callingState([PaymentGateway::class], [chargeCall('ok'), chargeCall('declined'), new FakeCall(PaymentGateway::class, 'refund', [], null, __FILE__, 1)]);

    expect($state->calls(PaymentGateway::class, 'charge'))->toBe(2)
        ->and($state->calls(PaymentGateway::class, 'refund'))->toBe(1)
        ->and($state->calls(PaymentGateway::class, 'void'))->toBe(0);
});

it('counts the calls that returned a value, a null or a thrown exception class', function () {
    $state = callingState([PaymentGateway::class], [chargeCall('ok'), chargeCall('ok'), chargeCall(null), chargeCall(new NotAllowed)]);

    expect($state->calls(PaymentGateway::class, 'charge', returned: 'ok'))->toBe(2)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: null))->toBe(1)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: NotAllowed::class))->toBe(1)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: new NotAllowed))->toBe(1)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: InvalidArgumentException::class))->toBe(0)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: 'declined'))->toBe(0);
});

it('does not match a returned value against a thrown exception of another class', function () {
    $state = callingState([PaymentGateway::class], [chargeCall(new NotAllowed)]);

    expect($state->calls(PaymentGateway::class, 'charge', returned: new InvalidArgumentException))->toBe(0)
        ->and($state->calls(PaymentGateway::class, 'charge', returned: 5))->toBe(0);
});

it('matches a call that returned a class name as plain text', function () {
    $state = callingState([PaymentGateway::class], [chargeCall(NotAllowed::class)]);

    expect($state->calls(PaymentGateway::class, 'charge', returned: NotAllowed::class))->toBe(1);
});

it('throws for a class that is not faked', function () {
    expect(fn () => callingState([PaymentGateway::class], [])->calls(Order::class, 'save'))
        ->toThrow(LogicException::class, '['.Order::class.'] is not faked');
});

it('throws for a filter it does not know', function () {
    expect(fn () => callingState([PaymentGateway::class], [])->calls(PaymentGateway::class, 'charge', with: 1))
        ->toThrow(InvalidArgumentException::class, 'no filter [with]');
});

it('throws when a state without fake history is asked for calls', function () {
    expect(fn () => ordersState()->calls(PaymentGateway::class, 'charge'))->toThrow(LogicException::class, 'no fake call history');
});

it('freezes the call history when it is built', function () {
    $history = [chargeCall('ok')];
    $calls = new Calls([PaymentGateway::class], function () use (&$history): array {
        return $history;
    });
    $state = State::frozen(['orders'], fn (string $table): array => [], $calls);
    $history[] = chargeCall('ok');

    expect($state->calls(PaymentGateway::class, 'charge'))->toBe(1);
});

it('reads the queue and the clock from the closures it was given', function () {
    $jobs = [['class' => 'SendReceipt', 'position' => 0, 'label' => 'job SendReceipt']];
    $state = new State(['orders'], fn (string $table): array => [], null, fn (): array => $jobs, fn () => Carbon::parse('2026-01-02 03:04'));

    expect($state->queue())->toBe($jobs)->and($state->now()->format('Y-m-d H:i'))->toBe('2026-01-02 03:04');
});

it('freezes the queue and the clock when it is built', function () {
    $jobs = [['class' => 'SendReceipt', 'position' => 0, 'label' => 'job SendReceipt']];
    $now = Carbon::parse('2026-01-02 03:04');
    $state = State::frozen(['orders'], fn (string $table): array => [], null, function () use (&$jobs): array {
        return $jobs;
    }, function () use (&$now): Carbon {
        return $now;
    });
    $jobs = [];
    $now = Carbon::parse('2030-01-01');

    expect($state->queue())->toHaveCount(1)->and($state->now()->year)->toBe(2026);
});

it('hands out a copy of the clock so a rule cannot move it', function () {
    $state = State::frozen(['orders'], fn (string $table): array => [], null, null, fn () => Carbon::parse('2026-01-02 03:04'));
    $state->now()->addYear();

    expect($state->now()->year)->toBe(2026);
});

it('throws when the queue or the clock is not on', function () {
    $state = ordersState();

    expect(fn () => $state->queue())->toThrow(LogicException::class, 'withQueue()')
        ->and(fn () => $state->now())->toThrow(LogicException::class, 'atTimes()');
});
