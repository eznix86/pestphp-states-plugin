<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Database\RealConnections;
use Eznix86\PestStates\Report\Hints;
use Eznix86\PestStates\Report\ReplayWriter;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Throwable;

final class Builder
{
    private ?CallSpec $lastCall = null;

    private ?FakeMethod $lastHelper = null;

    private ?Closure $pendingWhen = null;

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
        $this->finish();
    }

    public function disarm(): void
    {
        $this->armed = false;
    }

    public function with(mixed ...$arguments): self
    {
        if (! $this->lastCall instanceof CallSpec) {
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

    public function mayThrow(string ...$classes): self
    {
        foreach ($classes as $class) {
            if (! is_a($class, Throwable::class, true)) {
                throw new LogicException(sprintf('mayThrow() takes exception classes, [%s] is not one.', $class));
            }

            $this->spec->mayThrow[] = $class;
        }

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

    public function concurrently(int $requests): self
    {
        if (! $this->lastCall instanceof CallSpec) {
            throw new LogicException('concurrently() must come right after canReceive().');
        }

        if ($requests < 2) {
            throw new LogicException('concurrently() takes at least 2 requests.');
        }

        $this->lastCall->concurrent = $requests;

        return $this;
    }

    public function watching(string ...$tables): self
    {
        array_push($this->spec->watching, ...array_values($tables));

        return $this;
    }

    public function onConnection(string $name): self
    {
        if (Laravel::active()) {
            RealConnections::assertSupported(Laravel::app(), $name);
        }

        $this->spec->connection = $name;

        return $this;
    }

    public function withQueue(): self
    {
        $this->spec->queue = true;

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

    public function mayCrash(): self
    {
        $this->spec->mayCrash = true;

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

    public function toNever(Closure $check, bool $negated = false): self
    {
        $this->spec->rules[] = new Rule(RuleKind::Never, $check, negated: $negated);

        return $this;
    }

    public function whenever(Closure $condition): self
    {
        $this->pendingWhen = $condition;

        return $this;
    }

    public function toEndUp(Closure $check): self
    {
        $this->spec->rules[] = new Rule(RuleKind::EndUp, $check, $this->pendingWhen);
        $this->pendingWhen = null;

        return $this;
    }

    public function toNeverStall(?Closure $unless = null): self
    {
        $this->spec->rules[] = new Rule(RuleKind::Stall, $unless);

        return $this;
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

    private function finish(): void
    {
        $this->assertLimitGiven();

        if ($this->spec->rules === []) {
            throw new LogicException('This exploration has no rules. End the chain with toNever(), toEndUp() or toNeverStall().');
        }

        if ($this->pendingWhen instanceof Closure) {
            throw new LogicException('whenever() must be followed by toEndUp().');
        }

        if ($this->spec->calls === []) {
            throw new LogicException('This exploration has no calls. Add canReceive() with the methods to try.');
        }

        $this->defineFakes();

        $maxSteps = Settings::maxSteps($this->spec->testFile, $this->spec->maxSteps);
        $result = (new Explorer($this->spec, Stores::for($this->spec), $maxSteps, Settings::maxStates($this->spec->testFile, $this->spec->maxStates), Settings::walks()))->explore();

        if (! $result->failure instanceof Failure && $result->notes !== [] && Settings::strict($this->spec->testFile, $this->spec->strict)) {
            $result = new Result(new Failure(FailureKind::Uncovered, [], notes: $result->notes), $result->states, $result->steps, $result->seconds, $result->complete, $result->paths, $result->seed);
        }

        Stats::record($this->spec->testName, $result->states, $result->steps, $result->seconds, $result->complete, $result->paths, $result->seed, $result->notes);

        if (! $result->failure instanceof Failure) {
            Assert::assertNull($result->failure);
            PassLine::add($result->states, $result->steps, $result->seconds, $result->complete, $result->seed);

            return;
        }

        $saved = Settings::$writeReplays ? (new ReplayWriter)->write($this->spec, $result->failure) : null;

        throw new ExpectationFailedException(Trace::render($this->spec, $result, Hints::for($result->failure), $saved));
    }
}
