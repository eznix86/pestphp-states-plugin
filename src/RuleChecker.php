<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\Store;
use Illuminate\Database\LazyLoadingViolationException;
use LogicException;
use ReflectionFunction;
use ReflectionNamedType;

final class RuleChecker
{
    /**
     * @var array<int, true>
     */
    private array $bugs = [];

    public function __construct(private readonly Spec $spec, private readonly Store $store) {}

    public function needsBefore(): bool
    {
        return array_any($this->spec->rules, fn (Rule $rule): bool => $rule->isBeforeAfter());
    }

    public function before(): Before
    {
        $checks = [];

        foreach ($this->spec->rules as $rule) {
            if ($rule->isBeforeAfter() && $rule->check instanceof Closure) {
                $checks[] = $rule->check;
            }
        }

        return new Before(
            array_any($checks, fn (Closure $check): bool => ! $this->wantsState($check)) ? $this->store->copy() : null,
            array_any($checks, $this->wantsState(...)) ? $this->store->frozenState() : null,
        );
    }

    public function holds(Closure $check): bool
    {
        $pass = new Pass($this->store);

        return (bool) $this->invoke($check, $this->argument($pass, $check));
    }

    public function watchesCommits(): bool
    {
        return array_any($this->spec->rules, fn (Rule $rule): bool => in_array($rule->kind, [RuleKind::Never, RuleKind::EveryStep], true));
    }

    /**
     * @param  list<Step>  $steps
     */
    public function never(array $steps, Before $before): ?Failure
    {
        $pass = new Pass($this->store);

        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind !== RuleKind::Never || ! $rule->check instanceof Closure) {
                continue;
            }

            if ($rule->negated && isset($this->bugs[$index])) {
                continue;
            }

            $broken = $rule->isBeforeAfter() ? $this->compare($pass, $rule->check, $before) : $this->invoke($rule->check, $this->argument($pass, $rule->check));

            if (! (bool) $broken) {
                continue;
            }

            if ($rule->negated) {
                $this->bugs[$index] = true;

                continue;
            }

            $lastStep = end($steps);
            $site = $lastStep === false ? false : end($lastStep->fakeCalls);

            return new Failure(FailureKind::RuleBroken, $steps, $rule, file: $site === false ? null : $site->file, line: $site === false ? null : $site->line);
        }

        return null;
    }

    /**
     * @param  list<Step>  $steps
     */
    public function step(array $steps, Step $step, Before $before): ?Failure
    {
        $pass = new Pass($this->store);

        foreach ($this->spec->rules as $rule) {
            if ($rule->kind !== RuleKind::EveryStep || ! $rule->check instanceof Closure) {
                continue;
            }

            if (! (bool) $this->compare($pass, $rule->check, $before)) {
                $site = end($step->fakeCalls);

                return new Failure(FailureKind::StepBroken, $steps, $rule, file: $site === false ? null : $site->file, line: $site === false ? null : $site->line);
            }
        }

        return null;
    }

    /**
     * @param  list<Step>  $steps
     * @param  array<int, bool>  $triggered
     */
    public function end(array $steps, array $triggered): ?Failure
    {
        $pass = new Pass($this->store);

        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind !== RuleKind::EndUp || ! $rule->check instanceof Closure) {
                continue;
            }

            if ($rule->when instanceof Closure && ! ($triggered[$index] ?? false)) {
                continue;
            }

            if (! (bool) $this->invoke($rule->check, $this->argument($pass, $rule->check))) {
                return new Failure(FailureKind::EndUpMissed, $steps, $rule);
            }
        }

        return null;
    }

    /**
     * @param  array<int, bool>  $triggered
     * @return array<int, bool>
     */
    public function trigger(array $triggered): array
    {
        $pass = new Pass($this->store);

        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind === RuleKind::EndUp && $rule->when instanceof Closure && (bool) $this->invoke($rule->when, $this->argument($pass, $rule->when))) {
                $triggered[$index] = true;
            }
        }

        return $triggered;
    }

    public function watchesLiveness(): bool
    {
        return $this->spec->liveness() !== [];
    }

    /**
     * @return array<int, Holds>
     */
    public function observe(): array
    {
        $pass = new Pass($this->store);

        return array_map(
            fn (Rule $rule): Holds => new Holds($rule->when instanceof Closure && (bool) $this->invoke($rule->when, $this->argument($pass, $rule->when)), $rule->check instanceof Closure && (bool) $this->invoke($rule->check, $this->argument($pass, $rule->check))),
            $this->spec->liveness(),
        );
    }

    public function satisfied(): bool
    {
        $negated = array_filter($this->spec->rules, fn (Rule $rule): bool => $rule->negated);

        return $negated !== []
            && count($negated) === count($this->bugs)
            && count($negated) === count($this->spec->rules);
    }

    public function missingBug(): ?Failure
    {
        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->negated && ! isset($this->bugs[$index])) {
                return new Failure(FailureKind::BugNotFound, [], $rule);
            }
        }

        return null;
    }

    private function argument(Pass $pass, Closure $check): ?object
    {
        return $this->wantsState($check) ? $pass->state() : $pass->subject();
    }

    private function compare(Pass $pass, Closure $check, Before $before): mixed
    {
        $earlier = $this->wantsState($check) ? $before->state : $before->subject;

        return $this->invoke($check, $earlier, $this->argument($pass, $check));
    }

    private function invoke(Closure $check, mixed ...$arguments): mixed
    {
        try {
            return $check(...$arguments);
        } catch (LazyLoadingViolationException $e) {
            if (! $this->wantsState($check)) {
                throw $e;
            }

            throw new LogicException(sprintf('A row from the state cannot lazy load [%s]. Read the related rows with $state->rows() or $state->row().', $e->relation), 0, $e);
        }
    }

    private function wantsState(Closure $check): bool
    {
        $type = (new ReflectionFunction($check))->getParameters()[0] ?? null;
        $type = $type?->getType();

        return $type instanceof ReflectionNamedType ? $type->getName() === State::class : ($type === null && $this->spec->scenario());
    }
}
