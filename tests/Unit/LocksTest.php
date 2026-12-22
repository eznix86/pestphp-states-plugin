<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Lock;
use Eznix86\PestStates\Database\Locks;

function exclusive(string $row = '1'): Lock
{
    return new Lock('items', $row, true);
}

function shared(string $row = '1'): Lock
{
    return new Lock('items', $row, false);
}

it('blocks a request while another one holds a conflicting lock', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());

    expect($locks->blocks(2, shared()))->toBeTrue()
        ->and($locks->blocks(1, shared()))->toBeFalse()
        ->and($locks->blocks(2, shared('2')))->toBeFalse();
});

it('puts a request behind the oldest waiter that conflicts with it', function () {
    $locks = new Locks;
    $locks->hold(1, shared());
    $locks->wait(2, exclusive());

    expect($locks->blocks(3, shared()))->toBeTrue()
        ->and($locks->queuedBehind(3, shared()))->toBeTrue()
        ->and($locks->queuedBehind(3, shared('2')))->toBeFalse();
});

it('does not queue a request behind a waiter that does not conflict with it', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive('1'));
    $locks->wait(2, shared('1'));

    expect($locks->blocks(3, shared('2')))->toBeFalse();
});

it('lets a request that already holds the row pass the waiters', function () {
    $locks = new Locks;
    $locks->hold(1, shared());
    $locks->hold(3, shared());
    $locks->wait(2, exclusive());

    expect($locks->blocks(3, shared()))->toBeFalse();
});

it('does not put a waiter behind itself or behind a waiter that came later', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());
    $locks->wait(2, exclusive());
    $locks->wait(3, exclusive());

    expect($locks->queuedBehind(2, exclusive()))->toBeFalse()
        ->and($locks->queuedBehind(3, exclusive()))->toBeTrue();
});

it('keeps the first lock a request waits for', function () {
    $locks = new Locks;
    $locks->wait(2, exclusive('1'));
    $locks->wait(2, exclusive('2'));

    expect($locks->blocks(3, exclusive('1')))->toBeTrue()->and($locks->blocks(3, exclusive('2')))->toBeFalse();
});

it('hands a released lock to the oldest waiter first', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());
    $locks->wait(2, exclusive());
    $locks->wait(3, exclusive());

    $locks->release(1);

    expect($locks->waits(2))->toBeFalse()
        ->and($locks->waits(3))->toBeTrue()
        ->and($locks->all())->toEqual([2 => [exclusive()]])
        ->and($locks->heldAgainst(3, exclusive()))->toBeTrue();
});

it('hands a released lock to every waiter that can share it', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());
    $locks->wait(2, shared());
    $locks->wait(3, shared());
    $locks->wait(4, exclusive());

    $locks->release(1);

    expect(array_keys($locks->all()))->toBe([2, 3])
        ->and($locks->waits(4))->toBeTrue();
});

it('drops a waiter that releases before it is served', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());
    $locks->wait(2, exclusive());
    $locks->wait(3, exclusive());

    $locks->release(2);
    $locks->release(1);

    expect($locks->waits(2))->toBeFalse()->and(array_keys($locks->all()))->toBe([3]);
});

it('holds a lock once, and forgets it by value', function () {
    $locks = new Locks;
    $locks->hold(1, exclusive());
    $locks->hold(1, exclusive());
    $locks->hold(1, shared('2'));

    expect($locks->all()[1])->toEqual([exclusive(), shared('2')]);

    $locks->forget(1, exclusive());

    expect($locks->all()[1])->toEqual([shared('2')]);
});

it('keeps a waiting request out of the queue once it holds the lock', function () {
    $locks = new Locks;
    $locks->wait(2, exclusive());
    $locks->hold(2, exclusive());

    expect($locks->waits(2))->toBeFalse();
});
