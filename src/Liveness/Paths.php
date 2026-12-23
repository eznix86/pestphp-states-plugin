<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

use Closure;

final readonly class Paths
{
    /**
     * @param  array<string, int>  $distance
     * @param  array<string, Edge>  $via
     */
    private function __construct(public array $distance, public array $via) {}

    /**
     * @param  array<string, int>  $sources
     * @param  Closure(string): bool  $allowed
     */
    public static function from(Graph $graph, array $sources, Closure $allowed): self
    {
        $distance = [];
        $via = [];
        $buckets = [];

        foreach ($sources as $state => $start) {
            $distance[$state] = $start;
            $buckets[$start][] = $state;
        }

        while ($buckets !== []) {
            $level = min(array_keys($buckets)); // @pest-mutate-ignore: MinToMax
            $states = $buckets[$level];
            unset($buckets[$level]);

            foreach ($states as $state) {
                if ($distance[$state] !== $level) {
                    continue;
                }

                foreach ($graph->successors($state) as $edge) {
                    if (! $allowed($edge->to) || isset($distance[$edge->to]) && $distance[$edge->to] <= $level + 1) {
                        continue;
                    }

                    $distance[$edge->to] = $level + 1;
                    $via[$edge->to] = $edge;
                    $buckets[$level + 1][] = $edge->to;
                }
            }
        }

        return new self($distance, $via);
    }

    /**
     * @return list<Edge>
     */
    public function to(string $state): array
    {
        $edges = [];

        while (isset($this->via[$state])) {
            $edges[] = $this->via[$state];
            $state = $this->via[$state]->from;
        }

        return array_reverse($edges);
    }

    public function root(string $state): string
    {
        while (isset($this->via[$state])) {
            $state = $this->via[$state]->from;
        }

        return $state;
    }
}
