<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Pest\Expectation;

function receiptEventually(): Expectation
{
    return expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('receiptLater')->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->maxSteps(6);
}

it('lets a queued job wait forever unless running it is fair', function () {
    $message = explorationFailure(fn () => receiptEventually()
        ->fairly('receiptLater')
        ->toEventually(fn (Order $order) => $order->note === 'receipt sent'));

    expect($message)
        ->toContain('toEventually not met')
        ->toContain('after 1 step, then it can stop')
        ->toContain('1  receiptLater()')
        ->toContain("add fairly('runJob') if the steps are guaranteed to happen");
});

it('sends the receipt when the job runs fairly', function () {
    expect(explorationFailure(fn () => receiptEventually()
        ->fairly('receiptLater', 'runJob')
        ->toEventually(fn (Order $order) => $order->note === 'receipt sent')))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});
