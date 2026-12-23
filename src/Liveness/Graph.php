<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final class Graph
{
    /**
     * @var array<string, Observed>
     */
    private array $vertices = [];

    /**
     * @var array<string, list<int>>
     */
    private array $taken = [];

    /**
     * @var array<string, string>
     */
    private array $ids = [];

    /**
     * @var array<string, true>
     */
    private array $starts = [];

    /**
     * @var array<string, array<string, Edge>>
     */
    private array $out = [];

    /**
     * @param  list<int>  $taken
     */
    public function add(string $key, array $taken, Observed $observed): void
    {
        $this->ids[$key] = $observed->state;

        if (isset($this->vertices[$observed->state])) {
            return;
        }

        $this->vertices[$observed->state] = $observed;
        $this->taken[$observed->state] = $taken;
        $this->out[$observed->state] = [];
    }

    public function begin(string $state): void
    {
        $this->starts[$state] = true; // @pest-mutate-ignore: TrueToFalse
    }

    /**
     * @param  list<int>  $taken
     */
    public function connect(string $fromKey, int $option, string $to, array $taken): void
    {
        $from = $this->ids[$fromKey];
        $action = $this->vertices[$from]->actions[$option];

        $this->out[$from][$to.'|'.$action->key] ??= new Edge($from, $to, $action, array_slice($taken, count($this->taken[$from])));
    }

    /**
     * @return list<string>
     */
    public function starts(): array
    {
        return array_values(array_filter(array_keys($this->starts), $this->has(...)));
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->vertices);
    }

    public function has(string $state): bool
    {
        return isset($this->vertices[$state]);
    }

    public function holds(string $state, int $rule): Holds
    {
        return $this->vertices[$state]->holds[$rule];
    }

    /**
     * @return list<Edge>
     */
    public function successors(string $state): array
    {
        return array_values(array_filter($this->out[$state], fn (Edge $edge): bool => $this->has($edge->to)));
    }

    /**
     * @return list<Action>
     */
    public function enabled(string $state): array
    {
        return array_values(array_map(fn (Edge $edge): Action => $edge->action, $this->out[$state]));
    }

    /**
     * @return list<Edge>
     */
    public function edges(): array
    {
        return array_merge(...array_values(array_map(array_values(...), $this->out)));
    }
}
