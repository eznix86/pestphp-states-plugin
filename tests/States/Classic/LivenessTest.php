<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Classic\Api;
use Eznix86\PestStates\Tests\Fixtures\Classic\BusyException;
use Eznix86\PestStates\Tests\Fixtures\Classic\Order;
use Eznix86\PestStates\Tests\Fixtures\Classic\QueueLock;
use Eznix86\PestStates\Tests\Fixtures\Classic\RetryJob;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Pest\Expectation;

function classicQueueLock(bool $fifo): Expectation
{
    return expect(QueueLock::class)
        ->with(fifo: $fifo)
        ->canReceive('request')->with([0, 1])
        ->canReceive('grant')->with([0, 1])
        ->canReceive('release')->with([0, 1])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20);
}

function classicRetryJob(?int $maxAttempts): Expectation
{
    return expect(RetryJob::class)
        ->with(maxAttempts: $maxAttempts)
        ->fake(Api::class, fn ($fake) => $fake->shouldReceive('call')->mayReturn('ok', new BusyException))
        ->canReceive('run')
        ->canReceive('wake')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20);
}

function classicOrder(): Expectation
{
    return expect(Order::class)
        ->canReceive('pay')
        ->canReceive('remind')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20);
}

it('starves a waiting client when the scheduler may simply stop', function () {
    $message = explorationFailure(fn () => classicQueueLock(true)->toEventually(fn (QueueLock $l) => $l->served(0)));

    expect($message)
        ->toContain('toEventually not met')
        ->toContain('then repeats forever:')
        ->toContain('add fairly(')
        ->toContain('if the steps are guaranteed to happen');
});

it('serves a waiting client when grants and releases are weakly fair', function () {
    expect(explorationFailure(fn () => classicQueueLock(true)->fairly('grant', 'release')->toEventually(fn (QueueLock $l) => $l->served(0))))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('loops forever when a retry job never gives up', function () {
    $message = explorationFailure(fn () => classicRetryJob(null)->fairly('run', 'wake')->toEventually(fn (RetryJob $j) => $j->isFinished()));

    expect($message)
        ->toContain('toEventually not met')
        ->toContain('then repeats forever:')
        ->toContain('run()')
        ->toContain('wake()')
        ->not->toContain('add fairly(');
});

it('ends a retry job that gives up after a few attempts', function () {
    expect(explorationFailure(fn () => classicRetryJob(3)->fairly('run', 'wake')->toEventually(fn (RetryJob $j) => $j->isFinished())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('never pays an order when nothing forces the payment', function () {
    $message = explorationFailure(fn () => classicOrder()->toEventually(fn (Order $o) => $o->isPaid()));

    expect($message)->toContain('toEventually not met')->toContain('add fairly(')->toContain("'pay'");
});

it('never pays an order when only the reminders are fair', function () {
    $message = explorationFailure(fn () => classicOrder()->fairly('remind')->toEventually(fn (Order $o) => $o->isPaid()));

    expect($message)->toContain('then repeats forever:')->toContain('remind()')->not->toContain('add fairly(');
});

it('pays an order when pay is weakly fair', function () {
    expect(explorationFailure(fn () => classicOrder()->fairly('pay')->toEventually(fn (Order $o) => $o->isPaid())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('starves a client that is granted only now and then even when every step is weakly fair', function () {
    $message = explorationFailure(fn () => classicQueueLock(false)->fairly('request', 'grant', 'release')->toEventually(fn (QueueLock $l) => $l->served(0)));

    expect($message)
        ->toContain('toEventually not met')
        ->toContain('then repeats forever:')
        ->toContain('grant(1)')
        ->not->toContain('add fairly(');
});

it('serves that client when grants are strongly fair', function () {
    expect(explorationFailure(fn () => classicQueueLock(false)->fairly('request', 'release')->stronglyFairly('grant')->toEventually(fn (QueueLock $l) => $l->served(0))))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});
