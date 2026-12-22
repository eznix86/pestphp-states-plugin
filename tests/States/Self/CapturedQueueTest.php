<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Self\NothingToRun;
use Eznix86\PestStates\Tests\Fixtures\Self\QueueBench;

function transactions(): Closure
{
    return fn () => expect(QueueBench::class)
        ->canReceive('dispatch')->atMost()->once()
        ->canReceive('dispatchAfterCommit')->atMost()->twice()
        ->canReceive('begin')->atMost()->twice()
        ->canReceive('commit')->atMost()->twice()
        ->canReceive('rollback')->atMost()->twice()
        ->canReceive('runNext')->with([0])
        ->mayThrow(NothingToRun::class)
        ->maxSteps(14);
}

function failures(): Closure
{
    return fn () => expect(QueueBench::class)
        ->canReceive('dispatchFailing')->atMost()->twice()
        ->canReceive('dispatchChain')->with([false, true])->atMost()->once()
        ->canReceive('runNext')->with([0, 1])
        ->mayThrow(NothingToRun::class)
        ->maxSteps(14);
}

dataset('queues', ['with transactions' => [transactions(...)], 'with failing jobs and chains' => [failures(...)]]);

it('never runs a job twice', function (Closure $queue) {
    $queue()()
        ->toNever(fn (QueueBench $bench) => $bench->ranTwice());
})->with('queues');

it('never loses a job unless it was afterCommit and its transaction rolled back', function (Closure $queue) {
    $queue()()
        ->toNever(fn (QueueBench $bench) => $bench->lostAJob());
})->with('queues');

it('never runs a chain link before the one before it succeeded', function (Closure $queue) {
    $queue()()
        ->toNever(fn (QueueBench $bench) => $bench->ranBeforePredecessor());
})->with('queues');

it('never makes more attempts than the job allows', function (Closure $queue) {
    $queue()()
        ->toNever(fn (QueueBench $bench) => $bench->overTries());
})->with('queues');

it('never runs an afterCommit job whose transaction rolled back', function (Closure $queue) {
    $queue()()
        ->toNever(fn (QueueBench $bench) => $bench->ranAfterItsTransactionRolledBack());
})->with('queues');

it('settles every pushed job in the end, so a failing job does not retry forever', function () {
    expect(QueueBench::class)
        ->canReceive('dispatchFailing')->atMost()->once()
        ->canReceive('runNext')->with([0])
        ->mayThrow(NothingToRun::class)
        ->maxSteps(8)
        ->fairly('runNext')
        ->whenever(fn (QueueBench $bench) => $bench->hasPendingJob())
        ->toEventually(fn (QueueBench $bench) => ! $bench->hasPendingJob());
});
