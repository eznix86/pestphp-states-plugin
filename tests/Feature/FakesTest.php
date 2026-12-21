<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Invoice;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

function checkout(bool $idempotent = false): Closure
{
    return fn () => expect(Checkout::class)
        ->with(idempotent: $idempotent)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class);
}

it('finds a double charge when a timeout is retried and shows the idempotency hint', function () {
    $message = explorationFailure(fn () => checkout()()->toNever(fn (Checkout $c) => $c->chargeCount() > 1));

    expect($message)
        ->toContain('after 2 steps')
        ->toContain("1  pay(100)    PaymentGateway::charge → TimeoutException  status: 'unknown'")
        ->toContain("2  retry(100)  PaymentGateway::charge → 'ok'")
        ->toContain('✗')
        ->toContain('tests/Fixtures/Checkout.php:')
        ->toContain('Hint: PaymentGateway::charge threw TimeoutException, then was called again and succeeded. Send an idempotency key');
});

it('passes when the retry uses the same key', function () {
    checkout(idempotent: true)()->toNever(fn (Checkout $c) => $c->chargeCount() > 1);
});

it('makes every call to a fake its own choice', function () {
    $message = explorationFailure(fn () => checkout()()->toNever(fn (Checkout $c) => $c->log() === ['timeout', 'timeout', 'timeout']));

    expect(substr_count($message, 'TimeoutException'))->toBe(3);
});

it('shows no hint when no fake call threw before the failure', function () {
    $message = explorationFailure(fn () => checkout()()->toNever(fn (Checkout $c) => $c->isPaid()));

    expect($message)->toContain('toNever broken')->not->toContain('Hint:');
});

it('treats a Throwable from a fake that the subject does not catch as an unexpected exception at the call site', function () {
    $message = explorationFailure(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new RuntimeException('gateway down')))
        ->canReceive('pay')->with([100])
        ->toNever(fn () => false));

    expect($message)->toContain('unexpected exception')->toContain('RuntimeException at tests/Fixtures/Checkout.php:');
});

it('explores the outcomes of a helper the subject calls on itself', function () {
    $broken = explorationFailure(fn () => expect(Invoice::class)
        ->shouldReceive('fetchRate')->mayReturn(1.0, 1.2)
        ->canReceive('finalize')
        ->toNever(fn (Invoice $i) => $i->total() > 110));

    expect($broken)->toContain('Invoice::fetchRate → 1.2')->toContain('total: 120');

    expect(Invoice::class)
        ->shouldReceive('fetchRate')->mayReturn(1.0, 1.2)
        ->canReceive('finalize')
        ->toNever(fn (Invoice $i) => $i->total() > 120);
});

it('rejects a fake without outcomes', function () {
    expect(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge'))
        ->canReceive('pay')->with([1])
        ->toNever(fn () => false))->toThrow(LogicException::class, 'has no outcomes');
});

it('refuses shouldReceive() on a subject given as an instance', function () {
    $exploration = fn () => expect(new Wallet)
        ->shouldReceive('balance')->mayReturn(1)
        ->canReceive('deposit')->with([1])
        ->toNever(fn (Wallet $wallet) => false);

    expect($exploration)->toThrow(InvalidArgumentException::class, 'shouldReceive() on the subject needs a class, not an instance.');
});
