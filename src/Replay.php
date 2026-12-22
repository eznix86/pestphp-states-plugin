<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Liveness\Observed;
use Eznix86\PestStates\Liveness\Property;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Attempt;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Spec\SpecSetters;
use Eznix86\PestStates\Store\Store;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;

final class Replay
{
    use SpecSetters;

    private readonly Spec $spec;

    /**
     * @var list<array{method: string, arguments: list<mixed>, times: int, schedule: list<int>, kinds: list<string>, job: string|null, position: int, time: string|null}>
     */
    private array $script = [];

    /**
     * @var list<array{method: string, arguments: list<mixed>, times: int, schedule: list<int>, kinds: list<string>, job: string|null, position: int, time: string|null}>
     */
    private array $probes = [];

    /**
     * @var array<string, list<mixed>>
     */
    private array $outcomes = [];

    private ?int $loop = null;

    private bool $armed = true;

    public function __construct(mixed $subject)
    {
        if (! is_string($subject) && ! is_object($subject)) {
            throw new LogicException('replay() takes a class name or an instance.');
        }

        $this->spec = new Spec($subject);
        $this->spec->testFile = Location::callerFrame()['file'];
        $this->spec->testName = 'replay';
    }

    public function __destruct()
    {
        if ($this->armed) {
            $this->armed = false;
            $this->run();
        }
    }

    public function with(mixed ...$arguments): self
    {
        $this->spec->constructorArgs = $arguments;

        return $this;
    }

    /**
     * @param  class-string  $class
     * @param  array<string, list<mixed>>  $outcomes
     */
    public function fake(string $class, array $outcomes): self
    {
        $isSubject = is_object($this->spec->subject) ? $class === $this->spec->subject::class : $this->spec->subject === $class;
        $fake = new FakeSpec($class);

        foreach ($outcomes as $method => $list) {
            $this->outcomes[Run::label($class, $method)] = $list;
            $fake->methods[] = $this->fakeMethod($method, $list);
        }

        if ($isSubject) {
            array_push($this->spec->helpers, ...$fake->methods);
        } else {
            $this->spec->fakes[] = $fake;
        }

        return $this;
    }

    public function call(string $method, mixed ...$arguments): self
    {
        $this->script[] = $this->entry($method, array_values($arguments));

        return $this;
    }

    public function runJob(string $class, int $position = 0): self
    {
        $this->script[] = $this->jobEntry($class, $position);

        return $this;
    }

    public function at(string $time): self
    {
        Clock::assertValid($time);
        $this->script[array_key_last($this->script) ?? throw new LogicException('at() must come right after call().')]['time'] = $time;
        $this->spec->times = array_values(array_unique([...$this->spec->times, $time]));

        return $this;
    }

    public function concurrently(int $requests): self
    {
        $this->script[array_key_last($this->script) ?? throw new LogicException('concurrently() must come right after call().')]['times'] = $requests;

        return $this;
    }

    /**
     * @param  list<int>  $events
     * @param  list<string>  $kinds
     */
    public function interleave(array $events, array $kinds = []): self
    {
        $last = array_key_last($this->script) ?? throw new LogicException('interleave() must come right after call().');
        $call = $this->script[$last];
        $call['schedule'] = $events;
        $call['kinds'] = $kinds;
        $this->script[$last] = $call;
        $this->spec->mayCrash = $this->spec->mayCrash || $events !== [] && min($events) < 0;

        return $this;
    }

    public function thenRepeats(): self
    {
        $this->loop = count($this->script);

        return $this;
    }

    public function toNever(Closure $check): self
    {
        $this->spec->rules[] = new Rule(RuleKind::Never, $check);

        return $this;
    }

    /**
     * @param  list<array{0: string, 1: list<mixed>}>  $candidates
     */
    public function toNeverStall(array $candidates = [], ?Closure $unless = null): self
    {
        $this->spec->rules[] = new Rule(RuleKind::Stall, $unless);

        foreach ($candidates as [$method, $arguments]) {
            $this->probes[] = $method === 'job' ? $this->jobEntry($arguments[0] ?? null, $arguments[1] ?? 0) : $this->entry($method, $arguments);
        }

        return $this;
    }

    private function run(): void
    {
        $this->assertNoDanglingWhen();

        $calls = [...$this->script, ...$this->probes];
        $keys = $this->keys($calls);
        $scripted = array_slice($keys, 0, count($this->script));

        foreach ($calls as $call) {
            if ($call['job'] !== null) {
                continue;
            }

            $callSpec = new CallSpec($call['method']);
            $callSpec->concurrent = $call['times'];

            foreach ($call['arguments'] as $argument) {
                $callSpec->argumentOptions[] = [$argument];
            }

            $this->spec->calls[] = $callSpec;
        }

        if ($this->spec->liveness() !== [] || $this->loop !== null) {
            $this->lasso($scripted);

            return;
        }

        $attempt = $this->follow(count($this->script), $scripted);

        if ($attempt->failure instanceof Failure) {
            $this->fail($attempt->failure, $attempt->drift);
        }

        Assert::assertNull($attempt->failure);

        if (! $this->spec->hasRule(RuleKind::Stall) || $this->probes === []) {
            return;
        }

        $unless = $this->spec->firstRule(RuleKind::Stall)?->check;

        if ($unless instanceof Closure && $this->terminal($unless, $scripted)) {
            return;
        }

        foreach (array_keys($this->probes) as $probe) {
            $outcome = $this->play(count($this->script) + 1, $this->scripted([...$scripted, $keys[count($this->script) + $probe]]));

            if ($outcome->status !== Status::Refused) {
                return;
            }
        }

        $this->fail(new Failure(FailureKind::Stalled, $attempt->steps, new Rule(RuleKind::Stall), stalledCalls: $this->probes));
    }

    /**
     * @param  list<int|array{class: string, position: int}>  $scripted
     */
    private function lasso(array $scripted): void
    {
        if ($this->spec->liveness() === [] || $this->loop === null) {
            throw new LogicException('A liveness rule in a replay needs thenRepeats() before it, and thenRepeats() needs a liveness rule.');
        }

        $observed = [];
        $steps = [];

        foreach (range(0, count($scripted)) as $length) {
            $outcome = $this->play($length + 1, $this->scripted(array_slice($scripted, 0, $length)));

            if ($outcome->status === Status::Refused) {
                $this->fail(new Failure(FailureKind::Refused, $outcome->steps));
            }

            if ($outcome->failure instanceof Failure) {
                $this->fail($outcome->failure);
            }

            $steps = $outcome->steps;
            $observed[] = $outcome->observed ?? throw new LogicException('A liveness replay could not read its states.');
        }

        $attempt = new Attempt($this->unmet($observed, $steps), $steps);

        if ($attempt->failure instanceof Failure) {
            $this->fail($attempt->failure);
        }

        Assert::assertNull($attempt->failure);
    }

    /**
     * @param  list<Observed>  $observed
     * @param  list<Step>  $steps
     */
    private function unmet(array $observed, array $steps): ?Failure
    {
        $loop = $this->loop ?? 0;

        if ($observed[$loop]->state !== $observed[count($this->script)]->state) {
            return null;
        }

        foreach ($this->spec->liveness() as $index => $rule) {
            $states = array_map(fn (Observed $state): Holds => $state->holds[$index], $observed);

            if ((new Property($index, $rule))->violatedBy($states, $loop)) {
                return new Failure(FailureKind::LivenessBroken, $steps, $rule, loop: $loop);
            }
        }

        return null;
    }

    /**
     * @param  list<int|array{class: string, position: int}>  $scripted
     */
    private function terminal(Closure $unless, array $scripted): bool
    {
        $terminal = false;
        $store = Stores::for($this->spec);

        try {
            (new Explorer($this->spec, $store, count($this->script) + 1))->replay(
                $this->scripted($scripted),
                function (Store $store) use ($unless, &$terminal): ?Failure {
                    $terminal = (bool) $unless($store->subject());

                    return null;
                },
            );
        } finally {
            $store->stop();
        }

        return $terminal;
    }

    /**
     * @param  list<int|array{class: string, position: int}>  $script
     */
    private function follow(int $maxSteps, array $script): Attempt
    {
        $run = $this->scripted($script);
        $outcome = $this->play($maxSteps, $run);

        if ($outcome->status === Status::Refused) {
            return new Attempt(new Failure(FailureKind::Refused, $outcome->steps), $outcome->steps);
        }

        if ($outcome->failure instanceof Failure) {
            return new Attempt($outcome->failure, $outcome->steps);
        }

        $other = (new OtherOrders(
            $maxSteps,
            fn (array $forced): ScriptedRun => $this->scripted($script, $forced),
            fn (ScriptedRun $other): Outcome => $this->play($maxSteps, $other),
        ))->search($run);

        return $other ?? new Attempt(null, $outcome->steps);
    }

    private function play(int $maxSteps, ScriptedRun $run): Outcome
    {
        $store = Stores::for($this->spec);

        try {
            return (new Explorer($this->spec, $store, $maxSteps))->replay($run);
        } finally {
            $store->stop();
        }
    }

    /**
     * @param  list<int|array{class: string, position: int}>  $script
     * @param  array<int, int>  $forced
     */
    private function scripted(array $script, array $forced = []): ScriptedRun
    {
        return new ScriptedRun(
            $script,
            $this->outcomes,
            array_map(fn (array $call): array => $call['schedule'], $this->script),
            array_map(fn (array $call): ?string => $call['time'], $this->script),
            $forced,
            array_map(fn (array $call): array => $call['kinds'], $this->script),
            ! $this->spec->queue,
        );
    }

    /**
     * @return array{method: string, arguments: list<mixed>, times: int, schedule: list<int>, kinds: list<string>, job: string|null, position: int, time: string|null}
     */
    private function jobEntry(mixed $class, mixed $position): array
    {
        if (! is_string($class) || ! is_int($position)) {
            throw new LogicException('A job in toNeverStall() is [class, position].');
        }

        return [...$this->entry('job', []), 'job' => $class, 'position' => $position];
    }

    /**
     * @param  list<mixed>  $arguments
     * @return array{method: string, arguments: list<mixed>, times: int, schedule: list<int>, kinds: list<string>, job: string|null, position: int, time: string|null}
     */
    private function entry(string $method, array $arguments): array
    {
        return ['method' => $method, 'arguments' => $arguments, 'times' => 1, 'schedule' => [], 'kinds' => [], 'job' => null, 'position' => 0, 'time' => null];
    }

    /**
     * @param  list<array{method: string, arguments: list<mixed>, times: int, schedule: list<int>, kinds: list<string>, job: string|null, position: int, time: string|null}>  $entries
     * @return list<int|array{class: string, position: int}>
     */
    private function keys(array $entries): array
    {
        $next = 0;
        $keys = [];

        foreach ($entries as $entry) {
            $keys[] = $entry['job'] === null ? $next++ : ['class' => $entry['job'], 'position' => $entry['position']];
        }

        return $keys;
    }

    private function fail(Failure $failure, ?string $drift = null): never
    {
        if ($failure->kind === FailureKind::Unexpected && $failure->exception instanceof \Throwable) {
            throw $failure->exception;
        }

        throw new ExpectationFailedException(Trace::render($this->spec, new Result($failure, 1, count($failure->steps), 0.0), $drift, null));
    }

    /**
     * @param  list<mixed>  $outcomes
     */
    private function fakeMethod(string $name, array $outcomes): FakeMethod
    {
        $method = new FakeMethod($name);
        $method->mayReturn(...$outcomes);

        return $method;
    }
}
