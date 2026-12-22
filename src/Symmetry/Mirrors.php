<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

use Closure;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\Result\Step;
use LogicException;

final class Mirrors
{
    /**
     * @var array<string, Rep>
     */
    private array $reps = [];

    /**
     * @var array<string, true>
     */
    private array $met = [];

    /**
     * @param  Closure(list<int>): Outcome  $probe
     */
    public function __construct(private readonly Symmetry $symmetry, private readonly Closure $probe) {}

    public function represent(Outcome $outcome): Meeting
    {
        $rep = $this->reps[$outcome->fingerprint] = new Rep($outcome->taken, $outcome->options, self::stateOf($outcome), $outcome->steps);
        $stabilizer = $this->symmetry->stabilizer($rep->state);

        if ($stabilizer === [] || $this->failing($this->children($rep)) !== []) {
            return new Meeting;
        }

        foreach ($stabilizer as $permutation) {
            $verdict = $this->differ($permutation, $rep, $rep->options, $this->children($rep), false, $rep->steps, null);

            if ($verdict instanceof Failure) {
                return new Meeting(verdict: $verdict);
            }
        }

        return new Meeting;
    }

    public function meet(Outcome $outcome): Meeting
    {
        $state = self::stateOf($outcome);
        $raw = $state->raw();
        $rep = $this->reps[$outcome->fingerprint];

        if ($rep->state->raw() === $raw || isset($this->met[$raw])) {
            return new Meeting;
        }

        $this->met[$raw] = true;
        $children = $this->successors($outcome->taken, $outcome->options);
        $failing = $this->failing($children);

        if ($failing !== []) {
            return new Meeting($failing);
        }

        return new Meeting(verdict: $this->differ($this->symmetry->mapping($rep->state, $state), $rep, $outcome->options, $children, $outcome->cut, $outcome->steps, $outcome->steps));
    }

    /**
     * @param  list<array{method: string, arguments: list<mixed>}>  $mirrorOptions
     * @param  array<int, array<string, Outcome>>  $mirrorChildren
     * @param  list<Step>  $steps
     * @param  list<Step>|null  $mirrorPath
     */
    private function differ(Permutation $permutation, Rep $rep, array $mirrorOptions, array $mirrorChildren, bool $cut, array $steps, ?array $mirrorPath): ?Failure
    {
        $repChildren = $this->children($rep);
        $positions = [];

        foreach ($mirrorOptions as $position => $option) {
            $positions[self::signature($option)] ??= $position;
        }

        $matched = [];

        foreach ($rep->options as $position => $option) {
            $image = ['method' => $option['method'], 'arguments' => $this->symmetry->arguments($permutation, $option['arguments'])];
            $other = $positions[self::signature($image)] ?? null;

            if ($other === null && $cut) {
                continue;
            }

            if ($other === null) {
                return $this->failure($permutation, $rep, $option, $image, $steps, $mirrorPath, true);
            }

            $matched[$other] = true;
            $unlike = $this->unlike($permutation, $repChildren[$position], $mirrorChildren[$other]);

            if ($unlike !== null) {
                return $this->failure($permutation, $rep, $option, $image, $unlike[0]->steps, $mirrorPath, $unlike[1]);
            }
        }

        $extra = array_find_key($mirrorOptions, fn (array $option, int $position): bool => ! isset($matched[$position]));

        return $extra === null ? null : $this->failure($permutation, $rep, $mirrorOptions[$extra], $mirrorOptions[$extra], $steps, $mirrorPath, true);
    }

    /**
     * @param  array<string, Outcome>  $repChildren
     * @param  array<string, Outcome>  $mirrorChildren
     * @return array{Outcome, bool}|null
     */
    private function unlike(Permutation $permutation, array $repChildren, array $mirrorChildren): ?array
    {
        foreach ($mirrorChildren as $tail => $child) {
            $other = $repChildren[$tail] ?? null;

            if (! $other instanceof Outcome || ! $this->mirrored($permutation, $other, $child)) {
                return [$child, $other instanceof Outcome && (! $other->state instanceof State) !== ($child->state === null)];
            }
        }

        return array_diff_key($repChildren, $mirrorChildren) === [] ? null : [array_values($mirrorChildren)[0], false];
    }

    private function mirrored(Permutation $permutation, Outcome $of, Outcome $outcome): bool
    {
        if (! $of->state instanceof State || ! $outcome->state instanceof State) {
            return $of->state === $outcome->state && $of->status === $outcome->status;
        }

        return $this->symmetry->mirrored($permutation, $of->state, $outcome->state);
    }

    /**
     * @param  array{method: string, arguments: list<mixed>}  $option
     * @param  array{method: string, arguments: list<mixed>}  $image
     * @param  list<Step>  $steps
     * @param  list<Step>|null  $mirrorPath
     */
    private function failure(Permutation $permutation, Rep $rep, array $option, array $image, array $steps, ?array $mirrorPath, bool $oneSided): Failure
    {
        $values = [];

        foreach ($option['arguments'] as $position => $value) {
            if ($value !== $image['arguments'][$position]) {
                array_push($values, $value, $image['arguments'][$position]);
            }
        }

        $named = Symmetry::listed(array_values(array_unique($values === [] ? $permutation->moved() : $values, SORT_REGULAR)));
        $call = Trace::call($image['method'], $image['arguments']);
        $original = Trace::call($option['method'], $option['arguments']);

        $detail = match (true) {
            $oneSided => sprintf('%s are not alike: %s is allowed in one of the two mirror states and refused in the other.', $named, $call),
            $call === $original => sprintf('%s are not alike: %s leads to states that are not mirrors of each other.', $named, $call),
            default => sprintf('%s are not alike: after %s the state is not the mirror of the state after %s.', $named, $call, $original),
        };

        if ($mirrorPath !== null) {
            $detail .= sprintf(' They start from the states after %s and %s.', self::path($mirrorPath), self::path($rep->steps));
        }

        return new Failure(FailureKind::NotAlike, $steps, detail: $detail);
    }

    /**
     * @param  list<Step>  $steps
     */
    private static function path(array $steps): string
    {
        return $steps === [] ? 'no calls' : implode(', ', array_map(fn (Step $step): string => Trace::call($step->method, $step->arguments), $steps));
    }

    /**
     * @param  list<int>  $taken
     * @param  list<array{method: string, arguments: list<mixed>}>  $options
     * @return array<int, array<string, Outcome>>
     */
    private function successors(array $taken, array $options): array
    {
        $children = [];
        $base = count($taken) + 1;

        foreach (array_keys($options) as $option) {
            $pending = [[...$taken, $option]];

            while ($pending !== []) {
                $outcome = ($this->probe)(array_shift($pending));
                $children[$option][implode(',', array_slice($outcome->taken, $base))] = $outcome;

                foreach ($outcome->defaults as $default) {
                    for ($alternative = 1; $alternative < $default['count']; $alternative++) {
                        $pending[] = [...array_slice($outcome->taken, 0, $default['position']), $alternative];
                    }
                }
            }
        }

        return $children;
    }

    /**
     * @return array<int, array<string, Outcome>>
     */
    private function children(Rep $rep): array
    {
        return $rep->children ??= $this->successors($rep->taken, $rep->options);
    }

    /**
     * @param  array<int, array<string, Outcome>>  $children
     * @return list<Outcome>
     */
    private function failing(array $children): array
    {
        return array_values(array_filter(
            array_merge(...array_map(array_values(...), array_values($children))),
            fn (Outcome $outcome): bool => $outcome->status === Status::Failed,
        ));
    }

    private static function stateOf(Outcome $outcome): State
    {
        return $outcome->state ?? throw new LogicException('A boundary state has no form.');
    }

    /**
     * @param  array{method: string, arguments: list<mixed>}  $option
     */
    private static function signature(array $option): string
    {
        return $option['method'].serialize($option['arguments']);
    }
}
