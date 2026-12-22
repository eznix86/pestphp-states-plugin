<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Classic\Helpdesk;
use Eznix86\PestStates\Tests\Fixtures\Classic\Peterson;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Pest\Expectation;

function heldBackHelpdesk(bool $keepsEveryTicket): Expectation
{
    return expect(Helpdesk::class)
        ->with(keepsEveryTicket: $keepsEveryTicket)
        ->canReceive('submit')->with([0, 1])
        ->canReceive('answer')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(10)
        ->fairly('answer');
}

function heldBackPeterson(bool $givesWay, bool $usesTurn): Expectation
{
    return expect(Peterson::class)
        ->with(givesWay: $givesWay, usesTurn: $usesTurn)
        ->canReceive('raise')->with([0, 1])
        ->canReceive('giveWay')->with([0, 1])
        ->canReceive('enter')->with([0, 1])
        ->canReceive('leave')->with([0, 1])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20);
}

it('loses a request when the desk keeps only one ticket', function () {
    $message = explorationFailure(fn () => heldBackHelpdesk(false)
        ->whenever(fn (Helpdesk $desk) => $desk->isOpen(0))
        ->toEventually(fn (Helpdesk $desk) => $desk->isAnswered(0)));

    expect($message)->toContain('toEventually not met')->toContain('1  submit(0)')->toContain('2  submit(1)');
});

it('answers every request when the desk keeps every ticket', function () {
    expect(explorationFailure(fn () => heldBackHelpdesk(true)
        ->whenever(fn (Helpdesk $desk) => $desk->isOpen(0))
        ->toEventually(fn (Helpdesk $desk) => $desk->isAnswered(0))))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('keeps two processes out of the critical section and lets a waiting one in', function () {
    expect(explorationFailure(fn () => heldBackPeterson(true, true)
        ->fairly('raise', 'giveWay', 'enter', 'leave')
        ->toNever(fn (Peterson $lock) => $lock->isCritical(0) && $lock->isCritical(1))
        ->whenever(fn (Peterson $lock) => $lock->isWaiting(0))
        ->toEventually(fn (Peterson $lock) => $lock->isCritical(0))))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('lets two processes in together when each one gives the turn to itself', function () {
    $message = explorationFailure(fn () => heldBackPeterson(false, true)
        ->fairly('raise', 'giveWay', 'enter', 'leave')
        ->toNever(fn (Peterson $lock) => $lock->isCritical(0) && $lock->isCritical(1))
        ->whenever(fn (Peterson $lock) => $lock->isWaiting(0))
        ->toEventually(fn (Peterson $lock) => $lock->isCritical(0)));

    expect($message)->toContain('toNever broken, after 6 steps');
});

it('stops a waiting process forever when the turn is never used', function () {
    $message = explorationFailure(fn () => heldBackPeterson(true, false)
        ->fairly('raise', 'giveWay', 'enter', 'leave')
        ->toNever(fn (Peterson $lock) => $lock->isCritical(0) && $lock->isCritical(1))
        ->whenever(fn (Peterson $lock) => $lock->isWaiting(0))
        ->toEventually(fn (Peterson $lock) => $lock->isCritical(0)));

    expect($message)->toContain('toEventually not met');
});
