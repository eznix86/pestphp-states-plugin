<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

use Eznix86\PestStates\Spec\Fairness;
use Eznix86\PestStates\Spec\Spec;

final class Checker
{
    /**
     * @var array<string, bool>
     */
    private array $constraints = [];

    public function __construct(private readonly Graph $graph, private readonly Spec $spec)
    {
        foreach ($graph->edges() as $edge) {
            if (isset($spec->fairness[$edge->action->method])) {
                $this->constraints[$edge->action->key] = $spec->fairness[$edge->action->method] === Fairness::Strong;
            }
        }
    }

    public function counterexample(): ?Lasso
    {
        foreach ($this->spec->liveness() as $index => $rule) {
            $lasso = $this->search(new Property($index, $rule));

            if ($lasso instanceof Lasso) {
                return $lasso;
            }
        }

        return null;
    }

    private function search(Property $property): ?Lasso
    {
        $everywhere = Paths::from($this->graph, array_fill_keys($this->graph->starts(), 0), fn (): bool => true); // @pest-mutate-ignore: DecrementInteger,IncrementInteger
        $holds = fn (string $state): Holds => $this->graph->holds($state, $property->index);
        $allowed = fn (string $state): bool => $property->allows($holds($state));

        if ($property->constrainsPrefix()) {
            $starts = array_flip($this->graph->starts());
            $sources = array_filter(
                $everywhere->distance,
                fn (int $distance, string $state): bool => $property->starts($holds($state), isset($starts[$state])),
                ARRAY_FILTER_USE_BOTH,
            );
            $paths = Paths::from($this->graph, $sources, $allowed);
            $states = array_keys($paths->distance);
        } else {
            $paths = $everywhere;
            $states = array_filter(array_keys($everywhere->distance), $allowed);
        }

        $best = null;

        foreach ($this->components(array_fill_keys($states, true)) as $component) { // @pest-mutate-ignore: TrueToFalse
            if ($property->demands() && ! array_any(array_keys($component), fn (string $state): bool => $property->breaks($holds($state)))) {
                continue;
            }

            $entry = $this->nearest($component, $paths->distance);

            if ($best === null || $paths->distance[$entry] < $paths->distance[$best[1]]) {
                $best = [$component, $entry];
            }
        }

        if ($best === null) {
            return null;
        }

        [$component, $entry] = $best;
        $prefix = $property->constrainsPrefix() ? [...$everywhere->to($paths->root($entry)), ...$paths->to($entry)] : $paths->to($entry);
        $cycle = $this->cycle($component, $entry, $property);

        return new Lasso($property, $prefix, $cycle, $this->advice($cycle, $entry));
    }

    /**
     * @param  array<string, true>  $component
     * @param  array<string, int>  $distance
     */
    private function nearest(array $component, array $distance): string
    {
        $entry = null;

        foreach (array_keys($component) as $state) {
            if ($entry === null || $distance[$state] < $distance[$entry]) {
                $entry = $state;
            }
        }

        return (string) $entry; // @pest-mutate-ignore: RemoveStringCast
    }

    /**
     * @param  array<string, true>  $states
     * @return list<array<string, true>>
     */
    private function components(array $states): array
    {
        $fair = [];

        foreach ($this->strongComponents($states) as $component) {
            array_push($fair, ...$this->fair($component));
        }

        return $fair;
    }

    /**
     * @param  array<string, true>  $component
     * @return list<array<string, true>>
     */
    private function fair(array $component): array
    {
        [$inside, $enabled] = $this->profile($component);

        foreach ($this->constraints as $key => $strong) {
            if (isset($inside[$key]) || ! isset($enabled[$key])) {
                continue;
            }

            if ($strong) {
                return $this->components(array_diff_key($component, $enabled[$key]));
            }

            if (count($enabled[$key]) === count($component)) {
                return [];
            }
        }

        return [$component];
    }

    /**
     * @param  array<string, true>  $component
     * @return array{array<string, Edge>, array<string, array<string, true>>}
     */
    private function profile(array $component): array
    {
        $inside = [];
        $enabled = [];

        foreach (array_keys($component) as $state) {
            foreach ($this->graph->successors($state) as $edge) {
                if (isset($this->constraints[$edge->action->key]) && isset($component[$edge->to]) && ! isset($inside[$edge->action->key])) {
                    $inside[$edge->action->key] = $edge;
                }
            }

            foreach ($this->graph->enabled($state) as $action) {
                if (isset($this->constraints[$action->key])) {
                    $enabled[$action->key][$state] = true; // @pest-mutate-ignore: TrueToFalse
                }
            }
        }

        return [$inside, $enabled];
    }

    /**
     * @param  array<string, true>  $states
     * @return list<array<string, true>>
     */
    private function strongComponents(array $states): array
    {
        $index = [];
        $low = [];
        $open = [];
        $stack = [];
        $found = [];
        $counter = 0; // @pest-mutate-ignore: DecrementInteger,IncrementInteger
        $successors = [];

        foreach (array_keys($states) as $state) {
            $successors[$state] = array_values(array_unique(array_map( // @pest-mutate-ignore: UnwrapArrayUnique
                fn (Edge $edge): string => $edge->to,
                array_filter($this->graph->successors($state), fn (Edge $edge): bool => isset($states[$edge->to])),
            )));
        }

        foreach (array_keys($states) as $root) {
            if (isset($index[$root])) {
                continue;
            }

            $index[$root] = $low[$root] = $counter++;
            $stack[] = $root;
            $open[$root] = true; // @pest-mutate-ignore: TrueToFalse
            $work = [[$root, 0]];

            while ($work !== []) {
                $top = array_key_last($work);
                [$state, $cursor] = $work[$top];
                $targets = $successors[$state];

                if ($cursor < count($targets)) {
                    $work[$top][1]++;
                    $target = $targets[$cursor];

                    if (! isset($index[$target])) {
                        $index[$target] = $low[$target] = $counter++;
                        $stack[] = $target;
                        $open[$target] = true; // @pest-mutate-ignore: TrueToFalse
                        $work[] = [$target, 0];
                    } elseif (isset($open[$target])) {
                        $low[$state] = min($low[$state], $index[$target]);
                    }

                    continue;
                }

                array_pop($work);

                if ($low[$state] === $index[$state]) {
                    $component = [];

                    do {
                        $member = (string) array_pop($stack); // @pest-mutate-ignore: RemoveStringCast
                        unset($open[$member]);
                        $component[$member] = true; // @pest-mutate-ignore: TrueToFalse
                    } while ($member !== $state);

                    $found[] = $component;
                }

                if ($work !== []) {
                    $parent = $work[array_key_last($work)][0];
                    $low[$parent] = min($low[$parent], $low[$state]);
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, true>  $component
     * @return list<Edge>
     */
    private function cycle(array $component, string $entry, Property $property): array
    {
        [$inside, $enabled] = $this->profile($component);
        $within = fn (string $state): bool => isset($component[$state]);
        $fromEntry = Paths::from($this->graph, [$entry => 0], $within); // @pest-mutate-ignore: DecrementInteger,IncrementInteger
        $targets = [];

        foreach ($this->constraints as $key => $strong) {
            if (isset($inside[$key])) {
                $targets[] = $inside[$key];
            } elseif (isset($enabled[$key]) && ! $strong) { // @pest-mutate-ignore: BooleanAndToBooleanOr
                $targets[] = $this->closest($component, $fromEntry, fn (string $state): bool => ! isset($enabled[$key][$state]));
            }
        }

        if ($property->demands()) {
            $targets[] = $this->closest($component, $fromEntry, fn (string $state): bool => $property->breaks($this->graph->holds($state, $property->index)));
        }

        $edges = [];
        $at = $entry;

        while ($targets !== []) {
            $reach = Paths::from($this->graph, [$at => 0], $within); // @pest-mutate-ignore: DecrementInteger,IncrementInteger
            $pick = array_key_first($targets);

            foreach ($targets as $position => $target) {
                if ($reach->distance[$this->site($target)] < $reach->distance[$this->site($targets[$pick])]) {
                    $pick = $position;
                }
            }

            $target = $targets[$pick];
            unset($targets[$pick]);
            array_push($edges, ...$reach->to($this->site($target)));

            if ($target instanceof Edge) {
                $edges[] = $target;
            }

            $at = $target instanceof Edge ? $target->to : $target;
        }

        return $edges === [] ? [] : [...$edges, ...Paths::from($this->graph, [$at => 0], $within)->to($entry)]; // @pest-mutate-ignore: DecrementInteger,IncrementInteger
    }

    private function site(Edge|string $target): string
    {
        return $target instanceof Edge ? $target->from : $target;
    }

    /**
     * @param  array<string, true>  $component
     * @param  \Closure(string): bool  $matches
     */
    private function closest(array $component, Paths $fromEntry, \Closure $matches): string
    {
        $closest = null;

        foreach (array_keys($component) as $state) {
            if ($matches($state) && ($closest === null || $fromEntry->distance[$state] < $fromEntry->distance[$closest])) {
                $closest = $state;
            }
        }

        return (string) $closest; // @pest-mutate-ignore: RemoveStringCast
    }

    /**
     * @param  list<Edge>  $cycle
     */
    private function advice(array $cycle, string $entry): ?string
    {
        if ($cycle === []) {
            $methods = array_values(array_unique(array_map(fn (Action $action): string => $action->method, $this->graph->enabled($entry)))); // @pest-mutate-ignore: UnwrapArrayValues

            return $methods === []
                ? 'No call can run in this state, so nothing can make the condition true.'
                : sprintf('Nothing forces the next step, so the system can stop here: add fairly(%s) if the steps are guaranteed to happen.', $this->quoted($methods));
        }

        $visited = array_unique([$entry, ...array_map(fn (Edge $edge): string => $edge->to, $cycle)]);
        $taken = array_flip(array_map(fn (Edge $edge): string => $edge->action->key, $cycle));
        $seen = [];

        foreach ($visited as $state) {
            foreach ($this->graph->enabled($state) as $action) {
                $seen[$action->key]['action'] = $action;
                $seen[$action->key]['at'][$state] = true; // @pest-mutate-ignore: TrueToFalse
            }
        }

        $hints = [];

        foreach ($seen as $key => $enabled) {
            $method = $enabled['action']->method;
            $fairness = $this->spec->fairness[$method] ?? null; // @pest-mutate-ignore: CoalesceRemoveLeft

            if (isset($taken[$key]) || isset($hints[$method]) || $fairness === Fairness::Strong) {
                continue;
            }

            $hints[$method] = count($enabled['at']) === count($visited)
                ? sprintf("%s is possible at every step of this loop but never taken: declare fairly('%s') if it is guaranteed to happen.", $enabled['action']->label, $method)
                : sprintf("%s is possible at some steps of this loop but never taken: declare stronglyFairly('%s') if it is guaranteed to happen whenever it keeps being possible.", $enabled['action']->label, $method);
        }

        return $hints === [] ? null : implode(' ', $hints);
    }

    /**
     * @param  list<string>  $methods
     */
    private function quoted(array $methods): string
    {
        return implode(', ', array_map(fn (string $method): string => "'".$method."'", $methods));
    }
}
