<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Report\Hints;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Fairness;
use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Spec\SpecSetters;
use Eznix86\PestStates\Support\Entry;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionFunction;

final class Builder
{
    use SpecSetters;

    private ?CallSpec $lastCall = null;

    private ?FakeMethod $lastHelper = null;

    private bool $armed = true;

    private bool $atMost = false;

    /**
     * @var list<array{class-string, Closure(FakeSpec): mixed}>
     */
    private array $fakes = [];

    public function __construct(private readonly Spec $spec) {}

    public function __destruct()
    {
        if (! $this->armed) {
            return;
        }

        $this->armed = false;
        $unfinished = $this->unfinished();

        if ($unfinished instanceof LogicException) {
            UnfinishedChains::report($unfinished);

            return;
        }

        $file = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? null;

        if ($file !== null && Location::isInternal($file)) {
            UnfinishedChains::defer($this->finish(...));

            return;
        }

        $this->finish();
    }

    public function disarm(): void
    {
        $this->armed = false;
    }

    public function with(mixed ...$arguments): self
    {
        if (! $this->lastCall instanceof CallSpec) {
            if ($this->spec->scenario()) {
                throw new LogicException('start() takes no arguments. Put the setup in start(), or give values to a call with canReceive(...)->with([...]).');
            }

            $this->spec->constructorArgs = $arguments;

            return $this;
        }

        foreach ($arguments as $options) {
            if (! is_array($options) || $options === []) {
                throw new LogicException(sprintf('with() after canReceive(\'%s\') takes one non-empty array of values per argument.', $this->lastCall->method));
            }

            $this->lastCall->argumentOptions[] = array_values($options);
        }

        return $this;
    }

    public function canReceive(string $method): self
    {
        $this->assertLimitGiven();

        if ($method === 'start' && $this->spec->scenario()) {
            throw new LogicException('start() is the Init of a Scenario, not a call. Rename the method you want to try.');
        }

        $this->spec->calls[] = $this->lastCall = new CallSpec($method);
        $this->lastHelper = null;

        return $this;
    }

    public function once(): self
    {
        return $this->limit(1);
    }

    public function twice(): self
    {
        return $this->limit(2);
    }

    public function times(int $times): self
    {
        return $this->limit($times);
    }

    public function atMost(): self
    {
        if (! $this->lastCall instanceof CallSpec) {
            throw new LogicException('atMost() must come right after canReceive().');
        }

        $this->atMost = true;

        return $this;
    }

    /**
     * @param  class-string  $class
     * @param  Closure(FakeSpec): mixed  $define
     */
    public function fake(string $class, Closure $define): self
    {
        $this->fakes[] = [$class, $define];

        return $this;
    }

    public function shouldReceive(string $method): self
    {
        $this->spec->helpers[] = $this->lastHelper = new FakeMethod($method);
        $this->lastCall = null;

        return $this;
    }

    public function mayReturn(mixed ...$outcomes): self
    {
        if (! $this->lastHelper instanceof FakeMethod) {
            throw new LogicException('mayReturn() must come right after shouldReceive().');
        }

        $this->lastHelper->mayReturn(...$outcomes);

        return $this;
    }

    public function concurrently(?int $requests = null, ?string $with = null): self
    {
        if (! $this->lastCall instanceof CallSpec) {
            throw new LogicException('concurrently() must come right after canReceive().');
        }

        if ($with !== null && $requests !== null) {
            throw new LogicException('concurrently() takes a request count or with:, not both.');
        }

        if ($with !== null) {
            $this->lastCall->with = $with;

            return $this;
        }

        if ($requests === null) {
            throw new LogicException('concurrently() needs a request count or with:.');
        }

        if ($requests < 2) {
            throw new LogicException('concurrently() takes at least 2 requests.');
        }

        $this->lastCall->concurrent = $requests;

        return $this;
    }

    public function atTimes(string ...$times): self
    {
        if ($times === []) {
            throw new LogicException('atTimes() needs at least one time.');
        }

        foreach ($times as $time) {
            Clock::assertValid($time);
        }

        array_push($this->spec->times, ...array_values($times));

        return $this;
    }

    public function ignoring(string ...$fields): self
    {
        $this->spec->ignoring = array_values(array_unique([...$this->spec->ignoring, ...$fields]));

        return $this;
    }

    public function maxSteps(int $steps): self
    {
        $this->spec->maxSteps = $steps;

        return $this;
    }

    public function maxStates(int $states): self
    {
        if ($states < 1) {
            throw new LogicException('maxStates() takes at least 1 state.');
        }

        $this->spec->maxStates = $states;

        return $this;
    }

    public function strict(): self
    {
        $this->spec->strict = true;

        return $this;
    }

    public function fairly(string ...$methods): self
    {
        return $this->fair(Fairness::Weak, array_values($methods));
    }

    public function stronglyFairly(string ...$methods): self
    {
        return $this->fair(Fairness::Strong, array_values($methods));
    }

    public function toNever(Closure $check, bool $negated = false): self
    {
        $this->spec->add(new Rule(RuleKind::Never, $check, negated: $negated));

        return $this;
    }

    public function onEveryStep(Closure $check): self
    {
        if ((new ReflectionFunction($check))->getNumberOfParameters() < 2) {
            throw new LogicException('onEveryStep() takes a closure with two parameters: the subject before the step and after it.');
        }

        $this->spec->add(new Rule(RuleKind::EveryStep, $check));

        return $this;
    }

    public function toNeverStall(?Closure $unless = null): self
    {
        $this->spec->add(new Rule(RuleKind::Stall, $unless));

        return $this;
    }

    /**
     * @param  list<string>  $methods
     */
    private function fair(Fairness $fairness, array $methods): self
    {
        if ($methods === []) {
            throw new LogicException(sprintf('%s() needs at least one method.', $fairness === Fairness::Weak ? 'fairly' : 'stronglyFairly'));
        }

        foreach ($methods as $method) {
            if ($fairness === Fairness::Weak && ($this->spec->fairness[$method] ?? null) === Fairness::Strong) {
                continue;
            }

            $this->spec->fairness[$method] = $fairness;
        }

        return $this;
    }

    private function unknownFairness(): ?LogicException
    {
        $known = [...array_map(fn (CallSpec $call): string => $call->method, $this->spec->calls), ...($this->spec->queue ? ['runJob'] : [])];
        $unknown = array_find(array_keys($this->spec->fairness), fn (string $method): bool => ! in_array($method, $known, true));

        return $unknown === null ? null : new LogicException(sprintf("fairly('%s') names a step that is not in canReceive().", $unknown));
    }

    private function defineFakes(): void
    {
        foreach ($this->fakes as [$class, $define]) {
            $fake = new FakeSpec($class);
            $define($fake);

            foreach ($fake->methods as $method) {
                if ($method->outcomes === []) {
                    throw new LogicException(sprintf('Fake [%s::%s] has no outcomes. End it with mayReturn().', $class, $method->name));
                }
            }

            $this->spec->fakes[] = $fake;
        }
    }

    private function limit(int $times): self
    {
        if (! $this->lastCall instanceof CallSpec) {
            throw new LogicException('once(), twice() and times() must come right after canReceive().');
        }

        if ($times < 1) {
            throw new LogicException('A call limit must be at least 1.');
        }

        $this->lastCall->limit = $times;
        $this->lastCall->exact = ! $this->atMost;
        $this->atMost = false;

        return $this;
    }

    private function assertLimitGiven(): void
    {
        if ($this->atMost) {
            throw new LogicException('atMost() must be followed by once(), twice() or times().');
        }
    }

    private function unfinished(): ?LogicException
    {
        return match (true) {
            $this->atMost => new LogicException('atMost() must be followed by once(), twice() or times().'),
            $this->spec->rules === [] => new LogicException('This exploration has no rules. End the chain with toNever(), onEveryStep(), toEndUp(), toNeverStall() or toEventually().'),
            $this->spec->fairness !== [] && $this->spec->liveness() === [] => new LogicException('fairly() and stronglyFairly() need a liveness rule: toEventually(), toAlwaysEventually() or toEventuallyAlways().'),
            default => $this->danglingWhen() ?? ($this->spec->calls === [] ? new LogicException('This exploration has no calls. Add canReceive() with the methods to try.') : $this->unknownFairness()),
        };
    }

    private function finish(): void
    {
        $this->defineFakes();

        $folders = Settings::folders();
        $maxSteps = Settings::maxSteps($this->spec->testFile, $this->spec->maxSteps);
        $guard = SizeGuard::forIni($folders->maxStates($this->spec->testFile, $this->spec->maxStates));
        $result = (new Explorer($this->spec, Stores::for($this->spec), $maxSteps, $guard, Settings::walks()))->explore();

        if (! $result->failure instanceof Failure && $result->notes !== [] && $folders->strict($this->spec->testFile, $this->spec->strict)) {
            $result = new Result(new Failure(FailureKind::Uncovered, [], notes: $result->notes), $result->states, $result->steps, $result->seconds, $result->complete, $result->paths, $result->seed);
        }

        Stats::record(new Entry($this->spec->testName, $result->states, $result->steps, $result->seconds, $result->complete, $result->seed, $result->notes));

        if (! $result->failure instanceof Failure) {
            Assert::assertNull($result->failure);
            PassLine::add($result->states, $result->steps, $result->seconds, $result->complete, $result->seed);

            return;
        }

        throw new ExpectationFailedException(Trace::render($this->spec, $result, Hints::for($result->failure)));
    }
}
