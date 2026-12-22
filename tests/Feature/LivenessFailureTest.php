<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Classic\Api;
use Eznix86\PestStates\Tests\Fixtures\Classic\BusyException;
use Eznix86\PestStates\Tests\Fixtures\Classic\RetryJob;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

function retryJobChain(): Closure
{
    return fn () => expect(RetryJob::class)
        ->with(maxAttempts: null)
        ->fake(Api::class, fn ($fake) => $fake->shouldReceive('call')->mayReturn('ok', new BusyException))
        ->canReceive('run')
        ->canReceive('wake')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20)
        ->fairly('run', 'wake');
}

it('prints the loop of a retry job that never finishes', function () {
    $message = explorationFailure(fn () => retryJobChain()()->toEventually(fn (RetryJob $job) => $job->isFinished()));

    expect($message)
        ->toContain('toEventually not met, after 0 steps, then 2 steps repeat')
        ->toContain('then repeats forever:')
        ->toMatch('/1  run\(\)\s+Api::call → BusyException/')
        ->toContain('2  wake()');
});

it('names both closures of a one-line whenever and toEventually in the failure', function () {
    $message = explorationFailure(fn () => retryJobChain()()->whenever(fn (RetryJob $job) => $job->isQueued())->toEventually(fn (RetryJob $job) => $job->isFinished()));

    expect($message)->toContain(<<<'PHP'
        whenever(fn (RetryJob $job) => $job->isQueued())->toEventually(fn (RetryJob $job) => $job->isFinished()) never becomes true on this path.
        PHP);
});
