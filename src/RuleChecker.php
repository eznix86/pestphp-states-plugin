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

    public function watchesCommits(): bool
    {
        return array_any($this->spec->rules, fn (Rule $rule): bool => in_array($rule->kind, [RuleKind::Never, RuleKind::EveryStep], true));
    }

    /**
     * @param  list<Step>  $steps
     */
    public function never(array $steps, ?object $before): ?Failure
    {
        $subject = $this->store->current();

        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind !== RuleKind::Never || ! $rule->check instanceof Closure) {
                continue;
            }

            if ($rule->negated && isset($this->bugs[$index])) {
                continue;
            }

            $broken = $rule->isBeforeAfter() ? ($rule->check)($before, $subject) : ($rule->check)($subject);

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
    public function step(array $steps, Step $step, ?object $before): ?Failure
    {
        $subject = $this->store->current();

        foreach ($this->spec->rules as $rule) {
            if ($rule->kind !== RuleKind::EveryStep || ! $rule->check instanceof Closure) {
                continue;
            }

            if (! (bool) ($rule->check)($before, $subject)) {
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
        $subject = $this->store->current();

        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind !== RuleKind::EndUp || ! $rule->check instanceof Closure) {
                continue;
            }

            if ($rule->when instanceof Closure && ! ($triggered[$index] ?? false)) {
                continue;
            }

            if (! (bool) ($rule->check)($subject)) {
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
        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind === RuleKind::EndUp && $rule->when instanceof Closure && (bool) ($rule->when)($this->store->current())) {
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
        $subject = $this->store->current();

        return array_map(
            fn (Rule $rule): Holds => new Holds($rule->when instanceof Closure && (bool) ($rule->when)($subject), $rule->check instanceof Closure && (bool) ($rule->check)($subject)),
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
}
