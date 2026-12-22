<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;

final readonly class Property
{
    public function __construct(public int $index, public Rule $rule) {}

    public function kind(): RuleKind
    {
        return $this->rule->kind;
    }

    public function allows(Holds $holds): bool
    {
        return $this->rule->kind === RuleKind::EventuallyAlways || ! $holds->check;
    }

    public function demands(): bool
    {
        return $this->rule->kind === RuleKind::EventuallyAlways;
    }

    public function breaks(Holds $holds): bool
    {
        return ! $holds->check;
    }

    public function constrainsPrefix(): bool
    {
        return $this->rule->kind === RuleKind::Eventually;
    }

    public function starts(Holds $holds, bool $initial): bool
    {
        return ! $holds->check && ($this->rule->when instanceof \Closure ? $holds->when : $initial);
    }

    /**
     * @param  list<Holds>  $states
     */
    public function violatedBy(array $states, int $loop): bool
    {
        $cycle = array_slice($states, $loop, max(1, count($states) - 1 - $loop));
        $prefix = array_slice($states, 0, $loop);

        return match ($this->rule->kind) {
            RuleKind::AlwaysEventually => $this->never($cycle),
            RuleKind::EventuallyAlways => array_any($cycle, fn (Holds $holds): bool => ! $holds->check),
            default => $this->never($cycle) && ($this->rule->when instanceof \Closure ? $this->triggered($prefix, $cycle) : $this->never($prefix)),
        };
    }

    /**
     * @param  list<Holds>  $states
     */
    private function never(array $states): bool
    {
        return ! array_any($states, fn (Holds $holds): bool => $holds->check);
    }

    /**
     * @param  list<Holds>  $prefix
     * @param  list<Holds>  $cycle
     */
    private function triggered(array $prefix, array $cycle): bool
    {
        if (array_any($cycle, fn (Holds $holds): bool => $holds->when)) {
            return true;
        }

        $quiet = [];

        foreach (array_reverse($prefix) as $holds) {
            if ($holds->check) {
                break;
            }

            $quiet[] = $holds;
        }

        return array_any($quiet, fn (Holds $holds): bool => $holds->when);
    }
}
