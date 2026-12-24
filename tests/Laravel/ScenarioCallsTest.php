<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Scenario\PaymentScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\PingScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\QueueingScenario;
use Eznix86\PestStates\Tests\Fixtures\Scenario\WriterScenario;

function pingingScenario(): mixed
{
    return expect(PingScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'));
}

function payScenario(): mixed
{
    return expect(PaymentScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'));
}

it('counts the fake calls a rule can see', function () {
    $message = explorationFailure(fn () => payScenario()
        ->canReceive('pay')->with([100])->twice()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1));

    expect($message)->toContain('toNever broken, after 2 steps');
});

it('does not merge two paths that differ only in how often a fake was called', function () {
    $message = explorationFailure(fn () => pingingScenario()
        ->canReceive('ping')->twice()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') === 2));

    expect($message)->toContain('toNever broken, after 2 steps');
});

it('counts only the calls that returned the given outcome', function () {
    $message = explorationFailure(fn () => expect(PingScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('ping')->once()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge', returned: 'declined') === 1));

    expect($message)->toContain('toNever broken')->toContain("PaymentGateway::charge → 'declined'");
});

it('passes when no call returned the given outcome', function () {
    pingingScenario()
        ->canReceive('ping')->twice()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge', returned: 'declined') > 0);
    expect(true)->toBeTrue();
});

it('counts the calls that threw the given exception class', function () {
    $message = explorationFailure(fn () => expect(PingScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new NotAllowed))
        ->canReceive('ping')->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge', returned: NotAllowed::class) === 1));

    expect($message)->toContain('toNever broken');
});

it('counts the calls of requests that raced and have not committed', function () {
    $message = explorationFailure(fn () => payScenario()
        ->canReceive('pay')->with([100])->concurrently(2)
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 1));

    expect($message)->toContain('toNever broken');
});

it('hands the fake call count to the State before a step', function () {
    $message = explorationFailure(fn () => pingingScenario()
        ->canReceive('ping')->once()
        ->onEveryStep(fn (State $before, State $after) => $before->calls(PaymentGateway::class, 'charge') === $after->calls(PaymentGateway::class, 'charge')));

    expect($message)->toContain('onEveryStep broken');
});

it('throws when a rule counts calls of a class that is not faked', function () {
    expect(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->calls(Order::class, 'save') > 0))
        ->toThrow(LogicException::class, 'is not faked');
});

it('lists the pending jobs of a State when the queue is on', function () {
    $message = explorationFailure(fn () => expect(QueueingScenario::class)
        ->withQueue()
        ->canReceive('notify')->once()
        ->toNever(fn (State $state) => count($state->queue()) > 0));

    expect($message)->toContain('toNever broken, after 1 step')->toContain('queue: [SendReceipt]');
});

it('throws when a rule reads the queue without withQueue()', function () {
    expect(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->queue() !== []))
        ->toThrow(LogicException::class, 'withQueue()');
});

it('gives a State rule the explored clock', function () {
    $message = explorationFailure(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->twice()
        ->atTimes('23:59', '00:00')
        ->toNever(fn (State $state) => $state->now()->format('H:i') === '00:00'));

    expect($message)->toContain('toNever broken')->toContain('00:00');
});

it('throws when a rule reads the clock without atTimes() or withQueue()', function () {
    expect(fn () => expect(PaymentScenario::class)
        ->canReceive('cancel')->once()
        ->toNever(fn (State $state) => $state->now()->year > 0))
        ->toThrow(LogicException::class, 'atTimes()');
});

it('prints the scenario start in the trace header', function () {
    $message = explorationFailure(fn () => payScenario()
        ->canReceive('pay')->with([100])->once()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 0));

    expect($message)->toContain('PaymentScenario::start()')->not->toContain('new PaymentScenario');
});

it('points a broken rule at the app line that made the last write', function () {
    $message = explorationFailure(fn () => expect(WriterScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('rename')->once()
        ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'paid'));

    expect($message)->toContain('tests/Fixtures/Scenario/WriterScenario.php:21');
});

it('points a broken rule at the fake call when the step wrote nothing', function () {
    $message = explorationFailure(fn () => expect(WriterScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('chargeOnly')->once()
        ->toNever(fn (State $state) => $state->calls(PaymentGateway::class, 'charge') > 0));

    expect($message)->toContain('tests/Fixtures/Scenario/WriterScenario.php:27');
});

it('points a broken rule at the scenario method when the step wrote and called nothing', function () {
    $message = explorationFailure(fn () => expect(WriterScenario::class)
        ->canReceive('idle')->once()
        ->toNever(fn (State $state) => $state->row(Order::class, 1)->status === 'pending'));

    expect($message)->toContain('tests/Fixtures/Scenario/WriterScenario.php:30   idle()');
});

it('does not point at a write of an earlier step when the failing step wrote nothing', function () {
    $message = explorationFailure(fn () => expect(WriterScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('rename')->once()
        ->canReceive('idle')->once()
        ->onEveryStep(fn (State $before, State $after) => $before->row(Order::class, 1)->status === 'pending'));

    expect($message)->toContain('WriterScenario.php:30   idle()')->not->toContain('WriterScenario.php:21');
});
