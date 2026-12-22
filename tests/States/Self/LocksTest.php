<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Self\LockTable;

function lockTable(): Closure
{
    return fn () => expect(LockTable::class)
        ->canReceive('acquire')->with([1, 2], ['a', 'b'], ['shared', 'exclusive'])
        ->canReceive('commit')->with([1, 2])
        ->canReceive('rollback')->with([1, 2])
        ->maxSteps(8);
}

it('never gives one row to two exclusive holders', function () {
    lockTable()()
        ->toNever(fn (LockTable $table) => $table->exclusiveHolders('a') > 1 || $table->exclusiveHolders('b') > 1);
});

it('never gives a shared lock next to an exclusive lock of another request', function () {
    lockTable()()
        ->toNever(fn (LockTable $table) => $table->sharedNextToExclusive('a') || $table->sharedNextToExclusive('b'));
});

it('changes the holders of at most one request in a step', function () {
    lockTable()()
        ->onEveryStep(fn (LockTable $before, LockTable $after) => abs($after->holders() - $before->holders()) <= 1);
});

it('holds nothing for a request once it committed or rolled back', function () {
    lockTable()()
        ->toNever(fn (LockTable $table) => $table->leaks());
});

it('offers a blocked request again as soon as the holder is gone', function () {
    lockTable()()
        ->toNever(fn (LockTable $table) => $table->refusedWithoutCause());
});

it('frees every lock in the end once a request holds one', function () {
    expect(LockTable::class)
        ->canReceive('acquire')->with([1], ['a', 'b'], ['shared', 'exclusive'])
        ->canReceive('commit')->with([1])
        ->canReceive('rollback')->with([1])
        ->maxSteps(8)
        ->fairly('commit', 'rollback')
        ->whenever(fn (LockTable $table) => $table->blocksOthers())
        ->toEventually(fn (LockTable $table) => ! $table->blocksOthers());
});

it('gives a waiting request its lock in the end', function () {
    expect(LockTable::class)
        ->canReceive('acquire')->with([1, 2], ['a'], ['shared', 'exclusive'])
        ->canReceive('commit')->with([2])
        ->canReceive('rollback')->with([2])
        ->maxSteps(8)
        ->fairly('acquire', 'commit', 'rollback')
        ->whenever(fn (LockTable $table) => $table->isWaiting(1))
        ->toEventually(fn (LockTable $table) => $table->holds(1));
});
