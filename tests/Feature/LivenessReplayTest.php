<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Classic\Api;
use Eznix86\PestStates\Tests\Fixtures\Classic\BusyException;
use Eznix86\PestStates\Tests\Fixtures\Classic\Order;
use Eznix86\PestStates\Tests\Fixtures\Classic\RetryJob;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Support;
use PHPUnit\Framework\ExpectationFailedException;

function retryForever(?int $maxAttempts = null): Closure
{
    return fn () => expect(RetryJob::class)
        ->with(maxAttempts: $maxAttempts)
        ->fake(Api::class, fn ($fake) => $fake->shouldReceive('call')->mayReturn('ok', new BusyException))
        ->canReceive('run')
        ->canReceive('wake')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20)
        ->fairly('run', 'wake')
        ->toEventually(fn (RetryJob $job) => $job->isFinished());
}

it('writes a replay of the loop and marks where it starts repeating', function () {
    Settings::$writeReplays = true;
    $message = explorationFailure(retryForever());
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect($message)->toContain('Saved replay: ')
        ->and((string) file_get_contents($file))
        ->toContain("->call('run')")
        ->toContain("->call('wake')")
        ->toContain('->toEventually(fn (RetryJob $job) => $job->isFinished());')
        ->and(strpos((string) file_get_contents($file), '->thenRepeats()'))->toBeLessThan((int) strpos((string) file_get_contents($file), "->call('run')"));
});

it('writes a replay that fails while the loop exists and passes once the job gives up', function () {
    Settings::$writeReplays = true;
    explorationFailure(retryForever());
    $file = glob(Support::replayFolder().'/*.php')[0];

    [$red, $output] = Support::pest([$file]);

    expect($red)->toBeGreaterThan(0)
        ->and($output)->toContain('toEventually not met')
        ->and($output)->toContain('then repeats forever:');

    file_put_contents($file, preg_replace('/maxAttempts: \w+/', 'maxAttempts: 3', (string) file_get_contents($file)));

    [$green] = Support::pest([$file]);

    expect($green)->toBe(0);
});

it('fails a replay whose steps come back to the same state without the condition', function () {
    $message = explorationFailure(fn () => replay(Order::class)->mayThrow(NotAllowed::class)->thenRepeats()->call('remind')->call('remind')->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)->toContain('toEventually not met, after 0 steps, then 2 steps repeat')->toContain('then repeats forever:');
});

it('fails a replay that stops before the condition holds', function () {
    $message = explorationFailure(fn () => replay(Order::class)->call('remind')->thenRepeats()->toEventually(fn (Order $order) => $order->isPaid()));

    expect($message)->toContain('toEventually not met, after 1 step, then it can stop');
});

it('passes a replay whose steps never come back to the same state', function () {
    replay(Order::class)->thenRepeats()->call('remind')->toEventually(fn (Order $order) => $order->isPaid());
    replay(Order::class)->thenRepeats()->call('pay')->toEventually(fn (Order $order) => $order->isPaid());

    expect(true)->toBeTrue();
});

it('passes a replay whose loop reaches the condition', function () {
    replay(Order::class)->mayThrow(NotAllowed::class)->call('pay')->thenRepeats()->toEventually(fn (Order $order) => $order->isPaid());

    expect(true)->toBeTrue();
});

it('refuses a replay with thenRepeats() and no liveness rule', function () {
    expect(fn () => replay(Order::class)->call('remind')->thenRepeats()->toNever(fn (Order $order) => false))
        ->toThrow(LogicException::class, 'needs thenRepeats() before it');
});

it('refuses a replay with a liveness rule and no thenRepeats()', function () {
    expect(fn () => replay(Order::class)->call('remind')->toEventually(fn (Order $order) => $order->isPaid()))
        ->toThrow(LogicException::class, 'needs thenRepeats() before it');
});

it('fails a replay whose step is refused', function () {
    expect(fn () => replay(Order::class)->mayThrow(NotAllowed::class)->call('pay')->call('pay')->thenRepeats()->toEventually(fn (Order $order) => false))
        ->toThrow(ExpectationFailedException::class, 'call refused');
});

function leadsToRetry(): Closure
{
    return fn () => expect(RetryJob::class)
        ->with(maxAttempts: null)
        ->fake(Api::class, fn ($fake) => $fake->shouldReceive('call')->mayReturn('ok', new BusyException))
        ->canReceive('run')
        ->canReceive('wake')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(20)
        ->fairly('run', 'wake')
        ->whenever(fn (RetryJob $job) => $job->isQueued())->toEventually(fn (RetryJob $job) => $job->isFinished());
}

it('names both closures of a one-line whenever and toEventually in the failure', function () {
    expect(explorationFailure(leadsToRetry()))
        ->toContain('whenever(fn (RetryJob $job) => $job->isQueued())->toEventually(fn (RetryJob $job) => $job->isFinished()) never becomes true on this path.');
});

it('writes both closures of a one-line whenever and toEventually into the replay, and the replay passes on fixed code', function () {
    Settings::$writeReplays = true;
    explorationFailure(leadsToRetry());
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect((string) file_get_contents($file))
        ->toContain('->whenever(fn (RetryJob $job) => $job->isQueued())->toEventually(fn (RetryJob $job) => $job->isFinished());');

    [$red, $output] = Support::pest([$file]);

    expect($red)->toBeGreaterThan(0)->and($output)->toContain('then repeats forever:');

    file_put_contents($file, preg_replace('/maxAttempts: \w+/', 'maxAttempts: 3', (string) file_get_contents($file)));

    [$green] = Support::pest([$file]);

    expect($green)->toBe(0);
});
