<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Classic\Blinker;
use Eznix86\PestStates\Tests\Fixtures\Classic\Latch;
use Eznix86\PestStates\Tests\Fixtures\Classic\Order;
use Eznix86\PestStates\Tests\Fixtures\Classic\QueueLock;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Wallet;
use Pest\Expectation;

function payableOrder(): Expectation
{
    return expect(Order::class)->canReceive('pay')->canReceive('remind')->mayThrow(NotAllowed::class)->maxSteps(10);
}

function blinker(): Expectation
{
    return expect(Blinker::class)->canReceive('flip')->maxSteps(10);
}

function latch(): Expectation
{
    return expect(Latch::class)->canReceive('set')->canReceive('bump')->mayThrow(NotAllowed::class)->maxSteps(10);
}

it('reports a state where nothing can run and the condition is still false, without asking for fairness', function () {
    $message = explorationFailure(fn () => expect(Order::class)->canReceive('pay')->mayThrow(NotAllowed::class)->fairly('pay')->toEventually(fn (Order $order) => false));

    expect($message)
        ->toContain('toEventually not met, after 1 step, then it can stop')
        ->toContain('1  pay()')
        ->toContain('then repeats forever:')
        ->toContain('(no step: nothing makes the system move)')
        ->toContain('toEventually(fn (Order $order) => false) never becomes true on this path.')
        ->toContain('No call can run in this state, so nothing can make the condition true.')
        ->not->toContain('add fairly(');
});

it('counts the initial state when the condition already holds there', function () {
    expect(explorationFailure(fn () => expect(Order::class)->canReceive('remind')->maxSteps(5)->toEventually(fn (Order $order) => true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('lists the steps that could happen when the system may stop', function () {
    $message = explorationFailure(fn () => payableOrder()->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)
        ->toContain('toEventually not met, after 0 steps, then it can stop')
        ->toContain("add fairly('pay', 'remind') if the steps are guaranteed to happen");
});

it('suggests fairly for a step that stays possible all along a loop', function () {
    $message = explorationFailure(fn () => payableOrder()->fairly('remind')->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)
        ->toContain('toEventually not met, after 0 steps, then 2 steps repeat')
        ->toContain("pay() is possible at every step of this loop but never taken: declare fairly('pay') if it is guaranteed to happen.");
});

it('does not suggest fairness again for a step that is already strongly fair', function () {
    $message = explorationFailure(fn () => expect(QueueLock::class)
        ->with(fifo: false)
        ->canReceive('request')->with([0, 1])
        ->canReceive('grant')->with([0, 1])
        ->canReceive('release')->with([0, 1])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20)
        ->fairly('request', 'release')
        ->stronglyFairly('grant')
        ->toEventually(fn (QueueLock $lock) => $lock->served(0) && $lock->served(1)));

    expect($message)->not->toContain('declare');
});

it('keeps a method strongly fair when fairly() names it after stronglyFairly()', function () {
    $message = explorationFailure(fn () => expect(QueueLock::class)
        ->with(fifo: false)
        ->canReceive('request')->with([0, 1])
        ->canReceive('grant')->with([0, 1])
        ->canReceive('release')->with([0, 1])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20)
        ->stronglyFairly('grant')
        ->fairly('request', 'grant', 'release')
        ->toEventually(fn (QueueLock $lock) => $lock->served(0)));

    expect($message)->toBe('');
});

it('says leads-to holds when the trigger never happens', function () {
    expect(explorationFailure(fn () => payableOrder()->whenever(fn (Order $order) => false)->toEventually(fn (Order $order) => $order->isPaid())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('says leads-to holds when the answer comes together with the trigger', function () {
    expect(explorationFailure(fn () => payableOrder()->whenever(fn (Order $order) => $order->isPaid())->toEventually(fn (Order $order) => $order->isPaid())))->toBe('');
});

it('fails leads-to from the first state where the trigger holds', function () {
    $message = explorationFailure(fn () => payableOrder()
        ->fairly('remind')
        ->whenever(fn (Order $order) => $order->isReminded())
        ->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)
        ->toContain('toEventually not met, after 1 step, then 2 steps repeat')
        ->toContain('whenever(fn (Order $order) => $order->isReminded())->toEventually(fn (Order $order) => $order->isPaid()) never becomes true on this path.')
        ->toContain('1  remind()');
});

it('passes leads-to when the answer is guaranteed once the trigger holds', function () {
    expect(explorationFailure(fn () => payableOrder()->fairly('pay')->whenever(fn (Order $order) => $order->isReminded())->toEventually(fn (Order $order) => $order->isPaid())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('fails toAlwaysEventually when the condition stops coming back', function () {
    $message = explorationFailure(fn () => blinker()->fairly('flip')->toAlwaysEventually(fn (Blinker $blinker) => false));

    expect($message)
        ->toContain('toAlwaysEventually not met, after 0 steps, then 2 steps repeat')
        ->toContain('toAlwaysEventually(fn (Blinker $blinker) => false) stops being true for good on this path.');
});

it('fails toAlwaysEventually when the system may stop while the condition is false', function () {
    $message = explorationFailure(fn () => blinker()->toAlwaysEventually(fn (Blinker $blinker) => $blinker->isOn()));

    expect($message)->toContain('toAlwaysEventually not met, after 0 steps, then it can stop')->toContain("add fairly('flip')");
});

it('passes toAlwaysEventually when a fair step brings the condition back every time', function () {
    expect(explorationFailure(fn () => blinker()->fairly('flip')->toAlwaysEventually(fn (Blinker $blinker) => $blinker->isOn())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('fails toEventuallyAlways when the condition keeps flipping back', function () {
    $message = explorationFailure(fn () => blinker()->fairly('flip')->toEventuallyAlways(fn (Blinker $blinker) => $blinker->isOn()));

    expect($message)
        ->toContain('toEventuallyAlways not met, after 0 steps, then 2 steps repeat')
        ->toContain('keeps flipping back to false on this path.');
});

it('passes toEventuallyAlways when the condition latches', function () {
    expect(explorationFailure(fn () => latch()->fairly('set')->toEventuallyAlways(fn (Latch $latch) => $latch->isLatched())))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('fails toEventuallyAlways when the latch may never be set', function () {
    expect(explorationFailure(fn () => latch()->toEventuallyAlways(fn (Latch $latch) => $latch->isLatched())))->toContain("add fairly('set', 'bump')");
});

it('picks a loop that visits a state where the condition fails', function () {
    $message = explorationFailure(fn () => latch()->fairly('bump')->toEventuallyAlways(fn (Latch $latch) => $latch->isLatched()));

    expect($message)->toContain('toEventuallyAlways not met, after 0 steps, then 2 steps repeat')->toContain('bump()');
});

it('checks every liveness rule and reports the first one that fails', function () {
    $message = explorationFailure(fn () => payableOrder()
        ->fairly('pay')
        ->toEventually(fn (Order $order) => $order->isPaid())
        ->toAlwaysEventually(fn (Order $order) => false));

    expect($message)->toContain('toAlwaysEventually not met')->not->toContain('toEventually not met');
});

it('reports a broken safety rule before it looks at liveness', function () {
    $message = explorationFailure(fn () => payableOrder()->toNever(fn (Order $order) => $order->isPaid())->toEventually(fn (Order $order) => false));

    expect($message)->toContain('toNever broken, after 1 step');
});

it('cannot decide a liveness rule when maxSteps cuts the exploration', function () {
    $message = explorationFailure(fn () => expect(Wallet::class)->canReceive('deposit')->with([1])->maxSteps(3)->fairly('deposit')->toEventually(fn (Wallet $wallet) => $wallet->balance() >= 100));

    expect($message)
        ->toContain('toEventually cannot be decided')
        ->toContain('maxSteps 3 cut the exploration short, so toEventually(fn (Wallet $wallet) => $wallet->balance() >= 100) cannot be decided.')
        ->toContain('Raise maxSteps().');
    expect(lastExploration()->complete)->toBeFalse();
});

it('still reports a loop it found in a bounded run', function () {
    $message = explorationFailure(fn () => payableOrder()->maxSteps(2)->fairly('remind')->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)->toContain('toEventually not met')->not->toContain('cannot be decided');
});

it('cannot decide a liveness rule in a random run', function () {
    Settings::$random = true;
    Settings::$seed = 7;
    Settings::$walks = 5;

    $message = explorationFailure(fn () => payableOrder()->fairly('pay')->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)
        ->toContain('toEventually cannot be decided')
        ->toContain('A random run does not visit every state')
        ->toContain('Run it without --random.')
        ->toContain('Random run: repeat it with --random --seed=7');
});

it('refuses fairness with no liveness rule', function () {
    expect(unfinishedChain(fn () => expect(Order::class)->canReceive('pay')->fairly('pay')->toNever(fn (Order $order) => false)))
        ->toContain('fairly() and stronglyFairly() need a liveness rule');
});

it('refuses fairness for a method that is not a call', function () {
    expect(unfinishedChain(fn () => expect(Order::class)->canReceive('pay')->fairly('payy')->toEventually(fn (Order $order) => true)))
        ->toContain("fairly('payy') names a step that is not in canReceive().");
});

it('refuses runJob fairness without a queue', function () {
    expect(unfinishedChain(fn () => expect(Order::class)->canReceive('pay')->fairly('runJob')->toEventually(fn (Order $order) => true)))
        ->toContain("fairly('runJob') names a step that is not in canReceive().");
});

it('refuses fairly() without a method', function () {
    expect(fn () => expect(Order::class)->fairly())->toThrow(LogicException::class, 'fairly() needs at least one method.')
        ->and(fn () => expect(Order::class)->stronglyFairly())->toThrow(LogicException::class, 'stronglyFairly() needs at least one method.');
});

it('refuses whenever() before toAlwaysEventually() and toEventuallyAlways()', function () {
    expect(fn () => expect(Order::class)->whenever(fn () => true)->toAlwaysEventually(fn () => true))
        ->toThrow(LogicException::class, 'whenever() takes toEndUp() or toEventually(), not toAlwaysEventually().')
        ->and(fn () => expect(Order::class)->whenever(fn () => true)->toEventuallyAlways(fn () => true))
        ->toThrow(LogicException::class, 'not toEventuallyAlways().');
});

it('does not support not->toEventually()', function () {
    expect(fn () => expect(Order::class)->not->toEventually(fn () => true))->toThrow(BadMethodCallException::class, 'not->toEventually() is not supported');
});
