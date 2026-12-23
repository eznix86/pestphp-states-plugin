<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Database\LazyLoadingViolationException;

function paidStaysPaid(): Closure
{
    return fn (Order $before, Order $after) => $before->status !== 'paid' || $after->status === 'paid';
}

it('gives the rule the row as it was before the call, and as it is after', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('tamper')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(paidStaysPaid()));

    expect($message)
        ->toContain('onEveryStep broken, after 2 steps')
        ->toMatch("/2  tamper\\(\\)\\s+status: 'paid' -> 'tampered'\\s+<- this step/");
});

it('passes when no call changes a paid order', function () {
    expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(paidStaysPaid());
});

it('checks the step of a queued job against the row before the job ran', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->withQueue()
        ->canReceive('checkout')->once()
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (Order $before, Order $after) => $before->status !== 'pending' || $after->status === 'pending'));

    expect($message)
        ->toContain('onEveryStep broken, after 2 steps')
        ->toMatch("/2  job ChargeOrder\\s+.*status: 'pending' -> 'paid'.*<- this step/");
});

it('checks a step that runs two requests at the same time as one step', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('pay')->with([100])->once()->concurrently(2)
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (Order $before, Order $after) => $before->status === $after->status));

    expect($message)->toContain('onEveryStep broken, after 1 step')->toContain('<- this step');
});

it('keeps the row as it was when a refused call rolled its work back', function () {
    expect(Order::factory()->pending())
        ->canReceive('settleAtomically')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Order $order) => $order->status === 'paid');
});

it('checks the row a refused call left written', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->canReceive('settleThenFail')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Order $order) => $order->status === 'paid'));

    expect($message)->toContain('toNever broken, after 1 step')->toContain('1  settleThenFail()');
});

it('throws when a rule reads a relation of the row before the step', function () {
    expect(fn () => expect(Order::factory()->pending())
        ->canReceive('cancel')
        ->onEveryStep(fn (Order $before, Order $after) => $before->payments->count() === $after->payments->count()))
        ->toThrow(LazyLoadingViolationException::class);
});

it('gives null to the rule when the row was deleted', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('remove')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (?Order $before, ?Order $after) => $before?->status !== 'paid' || $after instanceof Order));

    expect($message)->toContain('onEveryStep broken, after 2 steps')->toContain('2  remove()');
});

it('gives null to a toNever rule when the row was deleted', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->canReceive('remove')
        ->toNever(fn (?Order $order) => ! $order instanceof Order));

    expect($message)->toContain('toNever broken, after 1 step');
});

it('shows the source line of the call that broke the rule on a model subject', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('tamper')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(paidStaysPaid()));

    expect($message)->toMatch('#tests/Fixtures/Laravel/Order\.php:156\s+tamper\(\)#');
});
