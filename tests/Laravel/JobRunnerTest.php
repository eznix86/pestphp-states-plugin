<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Queue\CapturedQueue;
use Eznix86\PestStates\Queue\JobRunner;
use Eznix86\PestStates\Queue\PendingJob;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Tests\Fixtures\Laravel\ScriptedJob;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\ManuallyFailedException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;

beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-01-01 09:00:00')));

afterEach(fn () => Carbon::setTestNow());

function runJob(object|string $job, mixed $data = null, int $attempts = 0): array
{
    $queue = new CapturedQueue(fn (): int => 0, 0);
    $entry = new PendingJob($job, $data, null, null, null, null);
    $entry->attempts = $attempts;
    $step = new Step('job', []);

    (new JobRunner(app(), $queue))->run($entry, $step);

    return [$step->outcome, $queue->jobs()];
}

it('hands the job a stand-in that reports the attempt number', function () {
    $job = new ScriptedJob('none');

    runJob($job);
    runJob($job, attempts: 2);

    expect($job->attemptsSeen)->toBe([1, 3]);
});

it('requeues a released job with the same attempt count, its delay and the next attempt', function (mixed $delay, string $text, int $seconds) {
    $job = new ScriptedJob('release', $delay);

    [$outcome, $queued] = runJob($job, attempts: 1);

    expect($outcome)->toBe('released, attempt 2 of 3, runs again in '.$text)
        ->and($queued)->toHaveCount(1)
        ->and($queued[0]->job)->toBe($job)
        ->and($queued[0]->attempts)->toBe(2)
        ->and($queued[0]->delay)->toBe($seconds)
        ->and($queued[0]->due?->getTimestamp())->toBeGreaterThanOrEqual(now()->getTimestamp() + $seconds)
        ->and($job->failures)->toBe([]);
})->with([
    'seconds' => [30, '30s', 30],
    'interval' => [new DateInterval('PT90S'), '90s', 90],
    'none' => [0, '0s', 0],
]);

it('turns a release date into the seconds until it', function () {
    [$outcome, $queued] = runJob(new ScriptedJob('release', now()->addMinutes(5)));

    expect($outcome)->toBe('released, attempt 1 of 3, runs again in 5m')->and($queued[0]->delay)->toBe(300);
});

it('never schedules a release before now', function () {
    [$outcome, $queued] = runJob(new ScriptedJob('release', -5));

    expect($outcome)->toBe('released, attempt 1 of 3, runs again in 0s')->and($queued[0]->delay)->toBe(0);
});

it('releases at once when the delay is null', function () {
    [$outcome, $queued] = runJob(new ScriptedJob('release', null));

    expect($outcome)->toBe('released, attempt 1 of 3, runs again in 0s')->and($queued[0]->delay)->toBeNull();
});

it('runs failed() with MaxAttemptsExceededException when the release reaches the tries', function (int $tries, string $text) {
    $job = new ScriptedJob('release');
    $job->tries = $tries;

    [$outcome, $queued] = runJob($job, attempts: $tries - 1);

    expect($outcome)->toBe('released, gave up after '.$text)
        ->and($queued)->toBe([])
        ->and($job->failures)->toHaveCount(1)
        ->and($job->failures[0])->toBeInstanceOf(MaxAttemptsExceededException::class)
        ->and($job->failures[0]->getMessage())->toBe(ScriptedJob::class.' has been attempted too many times.');
})->with([[3, '3 tries'], [2, '2 tries'], [1, '1 try']]);

it('counts a job with no tries as one try, and a tries of zero as one try', function (?int $tries) {
    $job = new ScriptedJob('release');
    $job->tries = $tries;

    [$outcome] = runJob($job);

    expect($outcome)->toBe('released, gave up after 1 try')->and($job->failures)->toHaveCount(1);
})->with([[null], [0]]);

it('reads the tries from an attribute and from a tries() method', function (object $job) {
    [$first, $queued] = runJob($job);
    [$second] = runJob($job, attempts: 1);

    expect($first)->toBe('released, attempt 1 of 2, runs again in 0s')
        ->and($queued)->toHaveCount(1)
        ->and($second)->toBe('released, gave up after 2 tries');
})->with([
    'attribute' => [fn () => new #[Tries(2)] class
    {
        use InteractsWithQueue;

        public function handle(): void
        {
            $this->release();
        }

        public function failed(Throwable $e): void {}
    }],
    'method' => [fn () => new class
    {
        use InteractsWithQueue;

        public function tries(): int
        {
            return 2;
        }

        public function handle(): void
        {
            $this->release();
        }
    }],
]);

it('runs failed() once with the given exception and never requeues a job that fails itself', function (mixed $given, string $class, string $outcome) {
    $job = new ScriptedJob('fail', $given);

    [$result, $queued] = runJob($job);

    expect($result)->toBe($outcome)
        ->and($queued)->toBe([])
        ->and($job->failures)->toHaveCount(1)
        ->and($job->failures[0])->toBeInstanceOf($class);
})->with([
    'exception' => [new TimeoutException, TimeoutException::class, 'failed: TimeoutException'],
    'text' => ['stop', ManuallyFailedException::class, 'failed: ManuallyFailedException'],
    'nothing' => [null, ManuallyFailedException::class, 'failed: ManuallyFailedException'],
]);

it('ends a deleted job without a retry or failed()', function () {
    $job = new ScriptedJob('delete');

    [$outcome, $queued] = runJob($job);

    expect($outcome)->toBe('deleted')->and($queued)->toBe([])->and($job->failures)->toBe([]);
});

it('says nothing about a job that ran through', function () {
    [$outcome] = runJob(new ScriptedJob('none'));

    expect($outcome)->toBeNull();
});

it('lets what the job asked for win over an exception it threw afterwards', function (string $action, string $outcome, int $failures) {
    $job = new ScriptedJob($action, null, new TimeoutException);

    [$result] = runJob($job);

    expect($result)->toStartWith($outcome)->and($job->failures)->toHaveCount($failures);
})->with([
    'release' => ['release', 'released, attempt 1 of 3', 0],
    'fail' => ['fail', 'failed: ManuallyFailedException', 1],
    'delete' => ['delete', 'deleted', 0],
]);

it('still retries a job that throws without asking for anything', function () {
    $job = new ScriptedJob('none', 0, new TimeoutException);

    [$outcome, $queued] = runJob($job);

    expect($outcome)->toBe('threw TimeoutException, attempt 1 of 3, will retry')->and($queued)->toHaveCount(1);

    [$gaveUp] = runJob($job, attempts: 2);

    expect($gaveUp)->toBe('threw TimeoutException, gave up after 3 tries')->and($job->failures)->toHaveCount(1);
});

it('says one try when a job that throws had only one', function () {
    $job = new ScriptedJob('none', 0, new TimeoutException);
    $job->tries = 1;

    expect(runJob($job)[0])->toBe('threw TimeoutException, gave up after 1 try');
});

it('lets a deadlock through even when the job has tries', function () {
    expect(fn () => runJob(new ScriptedJob('none', 0, new Deadlock)))->toThrow(Deadlock::class);
});

it('runs the chain catch callbacks when a job fails itself or releases past its tries', function (string $action, int $attempts) {
    $caught = [];
    $job = new ScriptedJob($action, null);
    $job->chainCatchCallbacks = [function (Throwable $e) use (&$caught): void {
        $caught[] = $e::class;
    }];

    runJob($job, attempts: $attempts);

    expect($caught)->toHaveCount(1);
})->with([['fail', 0], ['release', 2]]);

it('keeps the chain only when the job did not fail or release', function (string $action, int $left) {
    $job = new ScriptedJob($action, null);
    $job->chained = [serialize(new ScriptedJob('none'))];

    runJob($job, attempts: 2);

    expect($job->chained)->toHaveCount($left);
})->with([['none', 0], ['delete', 0], ['fail', 1], ['release', 1]]);

it('runs a handler string with the stand-in job and the data', function (string $handler, string $default) {
    $seen = new ArrayObject;
    app()->bind('scripted', fn () => new class($seen)
    {
        public function __construct(private ArrayObject $seen) {}

        public function handle(mixed $job, mixed $data): void
        {
            $this->seen->exchangeArray([$job::class, $data, 'handle']);
        }

        public function fire(mixed $job, mixed $data): void
        {
            $this->seen->exchangeArray([$job::class, $data, 'fire']);
        }

        public function other(mixed $job, mixed $data): void
        {
            $this->seen->exchangeArray([$job::class, $data, 'other']);
        }
    });

    runJob($handler, ['id' => 7]);

    expect($seen->getArrayCopy())->toBe([FakeJob::class, ['id' => 7], $default]);
})->with([['scripted', 'handle'], ['scripted@other', 'other'], ['scripted@fire', 'fire']]);

it('falls back to fire() when a handler string has no handle()', function () {
    $seen = new ArrayObject;
    app()->bind('firing', fn () => new class($seen)
    {
        public function __construct(private ArrayObject $seen) {}

        public function fire(): void
        {
            $this->seen->append('fired');
        }
    });

    runJob('firing');

    expect($seen->getArrayCopy())->toBe(['fired']);
});

it('refuses a handler that is not an object, has no method, or a job without handle()', function (object|string $job, string $message) {
    app()->bind('scalar', fn () => 'text');
    app()->bind('empty', fn () => new stdClass);

    expect(fn () => runJob($job))->toThrow(LogicException::class, $message);
})->with([
    'scalar' => ['scalar', 'The job [scalar] did not resolve to an object.'],
    'method' => ['empty@missing', 'The job [stdClass] has no method [missing].'],
    'handle' => [fn () => new stdClass, 'The job [stdClass] has no handle() method.'],
]);

it('lets a handler string release itself and gives up after one try', function () {
    app()->bind('releasing', fn () => new class
    {
        public function handle(mixed $job): void
        {
            $job->release(5);
        }
    });

    expect(runJob('releasing')[0])->toBe('released, gave up after 1 try');
});

it('runs a job that has no chain, no tries and no failed() through without a word', function () {
    $job = new class
    {
        public bool $ran = false;

        public function handle(): void
        {
            $this->ran = true;
        }
    };

    expect(runJob($job)[0])->toBeNull()->and($job->ran)->toBeTrue();
});

it('retries a job that throws when it has tries but no failed()', function () {
    $job = new class
    {
        public int $tries = 2;

        public function handle(): void
        {
            throw new TimeoutException;
        }
    };

    expect(runJob($job)[0])->toBe('threw TimeoutException, attempt 1 of 2, will retry');
});

it('gives up at once on a job that has failed() and no tries', function () {
    $job = new ScriptedJob('none', 0, new TimeoutException);
    $job->tries = null;

    expect(runJob($job)[0])->toBe('threw TimeoutException, gave up after 1 try')->and($job->failures)->toHaveCount(1);
});

it('throws on a closure job with no failure callback and handles one with a callback', function () {
    $plain = CallQueuedClosure::create(fn () => throw new TimeoutException);
    $caught = CallQueuedClosure::create(fn () => throw new TimeoutException)->onFailure(fn () => null);

    expect(fn () => runJob($plain))->toThrow(TimeoutException::class)
        ->and(runJob($caught)[0])->toBe('threw TimeoutException, gave up after 1 try');
});
