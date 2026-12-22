<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Classic\Backend;
use Eznix86\PestStates\Tests\Fixtures\Classic\DiningPhilosophers;
use Eznix86\PestStates\Tests\Fixtures\Classic\LockLeak;
use Eznix86\PestStates\Tests\Fixtures\Classic\LostUpdate;
use Eznix86\PestStates\Tests\Fixtures\Classic\TwoPhaseCommit;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

function classicLostUpdate(bool $locked): Closure
{
    return fn () => expect(LostUpdate::class)
        ->with(locked: $locked)
        ->canReceive('read')->with([0, 1])
        ->canReceive('write')->with([0, 1])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(8)
        ->toNever(fn (LostUpdate $c) => $c->finished() && $c->stored() !== 2);
}

function classicDoubleCharge(bool $idempotent): Closure
{
    return fn () => expect(Checkout::class)
        ->with(idempotent: $idempotent)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $c) => $c->chargeCount() > 1);
}

function classicTwoPhaseCommit(bool $waitsForEveryVote): Closure
{
    return fn () => expect(TwoPhaseCommit::class)
        ->with(waitsForEveryVote: $waitsForEveryVote)
        ->canReceive('vote')->with([1, 2], [true, false])
        ->canReceive('decide')
        ->canReceive('deliver')->with([1, 2])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(8)
        ->toNever(fn (TwoPhaseCommit $t) => $t->disagrees());
}

function classicPhilosophers(bool $lowerForkFirst): Closure
{
    return fn () => expect(DiningPhilosophers::class)
        ->with(lowerForkFirst: $lowerForkFirst)
        ->canReceive('takeFirst')->with([0, 1, 2])
        ->canReceive('takeSecond')->with([0, 1, 2])
        ->canReceive('finish')->with([0, 1, 2])
        ->mayThrow(NotAllowed::class)
        ->maxSteps(12)
        ->toNeverStall(unless: fn (DiningPhilosophers $d) => $d->allDone());
}

function classicLockLeak(bool $releasesOnError): Closure
{
    return fn () => expect(LockLeak::class)
        ->with(releasesOnError: $releasesOnError)
        ->fake(Backend::class, fn ($fake) => $fake->shouldReceive('fetch')->mayReturn('ok', new TimeoutException))
        ->canReceive('run')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(6)
        ->toNeverStall(unless: fn (LockLeak $l) => $l->isDone());
}

it('loses an update when two clients read before either writes', function () {
    expect(explorationFailure(classicLostUpdate(false)))
        ->toContain('toNever broken, after 4 steps')
        ->toContain('read(0)')
        ->toContain('read(1)');
});

it('keeps both updates when a read takes the lock', function () {
    expect(explorationFailure(classicLostUpdate(true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('charges a customer twice when a timeout is retried', function () {
    expect(explorationFailure(classicDoubleCharge(false)))->toContain('toNever broken, after 2 steps');
});

it('charges once when every attempt carries the same key', function () {
    expect(explorationFailure(classicDoubleCharge(true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('commits one participant while another aborts when the coordinator decides early', function () {
    expect(explorationFailure(classicTwoPhaseCommit(false)))->toContain('toNever broken, after 4 steps');
});

it('agrees on one outcome when the coordinator waits for every vote', function () {
    expect(explorationFailure(classicTwoPhaseCommit(true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('deadlocks when every philosopher takes the left fork first', function () {
    expect(explorationFailure(classicPhilosophers(false)))
        ->toContain('toNeverStall: stuck, after 3 steps')
        ->toContain('takeFirst(0)');
});

it('never deadlocks when every philosopher takes the lower fork first', function () {
    expect(explorationFailure(classicPhilosophers(true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});

it('keeps a lock forever when the error path forgets to release it', function () {
    expect(explorationFailure(classicLockLeak(false)))->toContain('toNeverStall: stuck, after 1 step');
});

it('frees the lock on the error path', function () {
    expect(explorationFailure(classicLockLeak(true)))->toBe('');
    expect(lastExploration()->complete)->toBeTrue();
});
