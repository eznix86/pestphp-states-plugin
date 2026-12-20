<?php

declare(strict_types=1);

use Carbon\Carbon;
use Eznix86\PestStates\Clock;
use Eznix86\PestStates\Queue\PendingJob;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Eznix86\PestStates\Tests\Support;

afterEach(function () {
    Carbon::setTestNow();
});

function receiptSent(string $call, mixed ...$arguments): Closure
{
    return fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive($call)->with(...array_map(fn (mixed $argument): array => [$argument], $arguments))->atMost()->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Order $order) => $order->note === 'receipt sent');
}

it('runs a delayed job as a step, moves the clock to its due time and shows the delay', function () {
    $start = Carbon::now();
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('receiptLater')->once()
        ->toNever(fn (Order $order) => $order->note === 'receipt sent' && Carbon::now()->diffInSeconds($start, true) >= 299));

    expect($message)
        ->toContain('2  job SendReceipt (after 5m)')
        ->toMatch('/job SendReceipt \(after 5m\)\s+at \d{4}-\d{2}-\d{2} \d{2}:\d{2}/')
        ->and(Carbon::hasTestNow())->toBeFalse();
});

it('does not move the clock back when a job was due earlier', function () {
    $step = new Step('job', []);
    $clock = new Clock;
    $later = Carbon::now()->addHour();
    $earlier = Carbon::now()->addMinutes(5);
    $clock->advance($later->copy(), $step);
    $clock->advance($earlier, new Step('job', []));
    $clock->restore();

    expect($step->now)->toBe($later->format('Y-m-d H:i'))->and($clock->fingerprint())->toBe($later->format('Y-m-d H:i:s'));
});

it('keeps the queue name and the connection name and shows them in the trace', function () {
    $message = explorationFailure(receiptSent('receiptOn', 'redis'));

    expect($message)->toContain('2  job SendReceipt on emails via redis');

    expect(explorationFailure(receiptSent('receiptOn', null)))->toContain('2  job SendReceipt on emails')->not->toContain(' via ');
});

it('captures an afterCommit job only when the transaction commits', function () {
    $message = explorationFailure(receiptSent('receiptAfterCommit', false));

    expect($message)->toContain('toNever broken, after 2 steps')->toContain('2  job SendReceipt');

    expect(explorationFailure(receiptSent('receiptAfterCommit', true)))->toBe('');
});

it('drops an afterCommit job when the process crashes before the commit', function () {
    expect(Order::factory()->pending())
        ->withQueue()
        ->mayCrash()
        ->canReceive('receiptAfterCommit')->with([false])->once()
        ->toNever(fn (Order $order) => $order->note === 'receipt sent' && $order->status !== 'committed');
});

it('runs a closure job, and tells it by where it was written', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('closureJob')->once()
        ->toNever(fn (Order $order) => $order->note === 'closure ran'));

    expect($message)->toMatch('/2  job closure at Order\.php:\d+/');
});

it('runs a job pushed as Class@method with its data', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('stringJob')->once()
        ->toNever(fn (Order $order) => $order->note === 'string job ran'));

    expect($message)->toContain('2  job NoteWriter@mark');
});

it('offers the next link of a chain only after the one before it succeeded', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('chain')->with([false])->once()
        ->toNever(fn (Order $order) => $order->note === 'abc'));

    expect($message)
        ->toContain('toNever broken, after 4 steps')
        ->toContain('2  job ChainLink')
        ->toContain('queue: [ChainLink]')
        ->toContain('queue: []')
        ->not->toContain('ChainLink, ChainLink');
});

it('drops the rest of a chain when a link fails', function () {
    expect(Order::factory()->pending())
        ->withQueue()
        ->canReceive('chain')->with([true])->once()
        ->toEndUp(fn (Order $order) => $order->note === 'a');
});

it('retries a failing job as a later step up to its tries, then runs failed()', function () {
    $message = explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new TimeoutException))
        ->canReceive('chargeLater')->once()
        ->toNever(fn (Order $order) => $order->status === 'failed'));

    expect($message)
        ->toContain('toNever broken, after 4 steps')
        ->toContain('threw TimeoutException, attempt 1 of 3, will retry')
        ->toContain('3  job FlakyCharge (attempt 2)')
        ->toContain('threw TimeoutException, gave up after 3 tries')
        ->toContain("status: 'failed'");
});

it('lets a retry succeed and reports no failure path then', function () {
    expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('chargeLater')->once()
        ->toNever(fn (Order $order) => $order->status === 'failed');
});

it('treats an exception in a job without tries or failed() by the normal rules', function () {
    $explore = fn (bool $listed) => fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new TimeoutException))
        ->canReceive('checkout')->once()
        ->mayThrow(...($listed ? [TimeoutException::class] : [NotAllowed::class]))
        ->toNever(fn () => false);

    expect(explorationFailure($explore(false)))->toContain('unexpected exception');
    $explore(true)();
});

it('writes a replay for a retried job, a delayed job and a chain, and they run again', function (string $call, array $arguments, string $needle) {
    Settings::$writeReplays = true;
    explorationFailure(fn () => expect(Order::factory()->pending())
        ->withQueue()
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new TimeoutException))
        ->canReceive($call)->with(...array_map(fn (mixed $argument): array => [$argument], $arguments))->once()
        ->toNever(fn (Order $order) => $order->status === 'failed' || $order->note === 'abc' || $order->note === 'receipt sent'));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))->toContain($needle);

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNever broken');
})->with([
    'retry' => ['chargeLater', [], '->runJob(\\Eznix86\\PestStates\\Tests\\Fixtures\\Laravel\\FlakyCharge::class)'],
    'delay' => ['receiptLater', [], '->runJob(\\Eznix86\\PestStates\\Tests\\Fixtures\\Laravel\\SendReceipt::class)'],
    'chain' => ['chain', [false], '->runJob(\\Eznix86\\PestStates\\Tests\\Fixtures\\Laravel\\ChainLink::class)'],
]);

it('describes a delay in the shortest whole unit', function (int $seconds, string $text) {
    expect(PendingJob::duration($seconds))->toBe($text);
})->with([[30, '30s'], [90, '90s'], [300, '5m'], [7200, '2h'], [172800, '2d']]);
