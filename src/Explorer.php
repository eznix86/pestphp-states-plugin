<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Database\Pruned;
use Eznix86\PestStates\Liveness\Action;
use Eznix86\PestStates\Liveness\Checker;
use Eznix86\PestStates\Liveness\Edge;
use Eznix86\PestStates\Liveness\Graph;
use Eznix86\PestStates\Liveness\Lasso;
use Eznix86\PestStates\Liveness\Observed;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\Store;
use Eznix86\PestStates\Symmetry\Mirrors;
use Eznix86\PestStates\Symmetry\Permutation;
use Eznix86\PestStates\Symmetry\Rebuilt;
use Eznix86\PestStates\Symmetry\State;
use Eznix86\PestStates\Symmetry\Symmetry;
use LogicException;
use SplPriorityQueue;
use Throwable;

final class Explorer
{
    /**
     * @var list<Option>
     */
    private readonly array $options;

    private readonly RuleChecker $rules;

    private readonly CoverageNotes $coverage;

    private readonly Symmetry $symmetry;

    private bool $reached = false;

    private bool $comparing = false;

    /**
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * @param  (Closure(list<int>): Run)|null  $runs
     */
    public function __construct(
        private readonly Spec $spec,
        private readonly Store $store,
        private readonly int $maxSteps,
        private readonly SizeGuard $guard = new SizeGuard,
        private readonly ?Walks $walks = null,
        private readonly ?Closure $runs = null,
    ) {
        $this->options = Option::allOf($spec);
        $this->rules = new RuleChecker($spec, $store);
        $this->coverage = new CoverageNotes($spec, $this->options);
        $this->symmetry = Symmetry::of($spec);
    }

    public function explore(): Result
    {
        $started = microtime(true);

        try {
            return $this->walks instanceof Walks ? $this->walk($started, $this->walks) : $this->search($started);
        } finally {
            $this->store->stop();
        }
    }

    /**
     * @param  Closure(Store, list<Step>, array<int, bool>, array<int, int>): ?Failure|null  $atBoundary
     */
    public function play(Run $run, ?Closure $atBoundary = null): Outcome
    {
        $this->store->start($this->spec, $run);

        $steps = [];
        $counts = array_fill(0, count($this->spec->calls), 0);
        $previous = $this->store->snapshot();
        $triggered = $this->rules->trigger([]);
        $images = $this->imagesOf($this->store->subject());
        $triggeredBy = array_map(fn (object $image): array => $this->rules->trigger([], $image), $images);

        while (true) {
            $available = $this->available($counts, count($steps));
            $this->coverage->offer($available);
            $this->reached = $this->reached || $this->need($counts) === 0;

            $capped = count($steps) >= $this->maxSteps;

            if ($capped || $available === []) {
                $cut = $this->hasMore($counts);
                $state = $this->reduces() && ($cut || $this->comparing) ? $this->stateOf($counts, $triggered, $triggeredBy) : null;
                $fingerprint = $cut && ! $this->walks instanceof Walks ? $this->fingerprintOf($counts, $triggered, $state, $triggeredBy) : '';

                if ($this->need($counts) > 0) {
                    return $this->outcome(Status::Unmet, $run, $steps, fingerprint: $fingerprint, cut: $cut, state: $state);
                }

                $skipped = $capped && ($this->walks instanceof Walks ? $cut : isset($this->seen[$fingerprint]));
                $failure = $skipped ? null : $this->rules->end($steps, $triggered);

                if (! $failure instanceof Failure && ! $skipped) {
                    foreach ($images as $index => $image) {
                        if ($this->rules->end($steps, $triggeredBy[$index], $image) instanceof Failure) {
                            return $this->permuted($run, $index);
                        }
                    }
                }

                return $this->outcome($failure instanceof Failure ? Status::Failed : Status::PathEnd, $run, $steps, fingerprint: $fingerprint, failure: $failure, cut: $cut, observed: $this->observed([], $counts, $triggered), state: $state);
            }

            if ($run->exhausted()) {
                $failure = $atBoundary?->__invoke($this->store, $steps, $triggered, $counts);
                $state = $this->reduces() ? $this->stateOf($counts, $triggered, $triggeredBy) : null;

                return $this->outcome(
                    $failure instanceof Failure ? Status::Failed : Status::Boundary,
                    $run,
                    $steps,
                    options: array_map(fn (Option $option): array => $option->described(), $available),
                    fingerprint: $this->fingerprintOf($counts, $triggered, $state, $triggeredBy),
                    failure: $failure,
                    cut: $this->trimmed($counts, count($steps)),
                    observed: $this->observed($available, $counts, $triggered),
                    state: $state,
                );
            }

            $option = $available[$run->chooseCall($available)];
            $step = $option->step();
            $steps[] = $step;

            if ($option->job === null) {
                $counts[$option->call]++;
            }

            $run->beginStep();

            if ($this->spec->times !== []) {
                $step->time = $run->chooseText('time', $this->spec->times);
            }

            $before = $this->rules->needsBefore() ? $this->store->copy() : null;

            try {
                $this->store->call($step);
            } catch (Throwable $e) {
                $step->fakeCalls = $run->fakeCalls();

                return $this->thrown($e, $run, $steps);
            }

            $this->coverage->allow($option);
            $step->fakeCalls = $run->fakeCalls();
            $current = $this->store->snapshot();
            $step->changes = array_diff_assoc($current, $previous) + array_fill_keys(array_diff(array_keys($previous), array_keys($current)), 'unset');
            $previous = $current;

            $failure = $this->rules->never($steps, $before);

            if ($failure instanceof Failure) {
                return $this->outcome(Status::Failed, $run, $steps, failure: $failure);
            }

            $images = $this->imagesOf($this->store->subject());
            $beforeImages = $before === null ? [] : $this->imagesOf($before);

            foreach ($images as $index => $image) {
                if ($this->rules->never($steps, $beforeImages[$index] ?? null, $image) instanceof Failure) {
                    return $this->permuted($run, $index);
                }
            }

            $triggered = $this->rules->trigger($triggered);

            foreach ($images as $index => $image) {
                $triggeredBy[$index] = $this->rules->trigger($triggeredBy[$index], $image);
            }
        }
    }

    /**
     * @param  list<int>  $prefix
     */
    private function run(array $prefix): Run
    {
        return $this->runs instanceof Closure ? ($this->runs)($prefix) : new Run($prefix, ! $this->spec->queue);
    }

    private function walk(float $started, Walks $walks): Result
    {
        $random = $walks->randomizer();
        $depth = 0;
        $done = 0;

        while ($done < $walks->count) {
            $run = new RandomRun($random);
            $outcome = $this->play($run);
            $this->coverage->absorb($run);
            $done++;
            $depth = max($depth, count($outcome->steps));

            if ($outcome->status === Status::Failed) {
                return new Result($outcome->failure, $done, $depth, microtime(true) - $started, paths: $done, seed: $walks->seed);
            }

            if ($this->rules->satisfied()) {
                break;
            }
        }

        $failure = $this->unreachable() ?? $this->rules->missingBug() ?? $this->unlive(null, false);

        return new Result($failure, $done, $depth, microtime(true) - $started, paths: $done, seed: $walks->seed, notes: $failure instanceof Failure ? [] : $this->coverage->notes($this->walks instanceof Walks));
    }

    private function search(float $started): Result
    {
        $queue = new SplPriorityQueue;
        $mirrors = $this->reduces() ? new Mirrors($this->symmetry, $this->probe(...)) : null;
        $sequence = 0;
        $queue->insert(new Item([]), [0, 0]);

        $nodes = [];
        $graph = $this->rules->watchesLiveness() && ! $this->walks instanceof Walks ? new Graph : null;
        $frontier = [];
        $bounded = false;
        $paths = 0;
        $depth = 0;

        while (! $queue->isEmpty()) {
            /** @var Item $item */
            $item = $queue->extract();

            if ($item->verdict instanceof Failure) {
                return new Result($item->verdict, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }

            $run = $this->run($item->prefix);
            $outcome = $this->play($run);
            $this->coverage->absorb($run);
            $paths += $outcome->status === Status::Pruned ? 0 : 1;
            $node = $item->node === null ? null : $nodes[$item->node];

            if ($outcome->status === Status::Failed) {
                return new Result($outcome->failure, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }

            $depth = max($depth, count($outcome->steps));

            if ($mirrors instanceof Mirrors && $item->prefix === [] && $outcome->status === Status::Boundary) {
                $this->assertStartsAlike($outcome);
            }

            if ($outcome->status !== Status::Refused && $outcome->status !== Status::Pruned) {
                $node?->accept($item->option);
            }

            if ($outcome->cut && $outcome->status !== Status::Boundary) {
                $frontier[$outcome->fingerprint] = true;
            }

            if ($graph instanceof Graph && $outcome->observed instanceof Observed) {
                $this->extend($graph, $item, $outcome, $outcome->observed);
            }

            if ($mirrors instanceof Mirrors && $outcome->status === Status::Boundary) {
                $meeting = isset($this->seen[$outcome->fingerprint]) ? $mirrors->meet($outcome) : $mirrors->represent($outcome);

                foreach ($meeting->failing as $failing) {
                    $queue->insert(new Item($failing->taken), [-count($failing->steps), -(++$sequence)]);
                }

                if ($meeting->verdict instanceof Failure) {
                    $queue->insert(new Item([], verdict: $meeting->verdict), [-count($meeting->verdict->steps), -(++$sequence)]);
                }
            }

            if ($outcome->status === Status::Boundary && ! isset($this->seen[$outcome->fingerprint])) {
                $this->seen[$outcome->fingerprint] = true;
                $bounded = $bounded || $outcome->cut;
                $this->guard->check(count($this->seen), $depth);
                $key = implode(',', $outcome->taken);
                $nodes[$key] = new Node($outcome->taken, $outcome->options);

                foreach (array_keys($outcome->options) as $index) {
                    $queue->insert(new Item([...$outcome->taken, $index], $key, $index), [-(count($outcome->steps) + 1), -(++$sequence)]);
                }
            }

            foreach ($outcome->defaults as $default) {
                for ($alternative = 1; $alternative < $default['count']; $alternative++) {
                    if ($node instanceof Node) {
                        $node->pending++;
                    }

                    $queue->insert(
                        new Item([...array_slice($outcome->taken, 0, $default['position']), $alternative], $item->node, $item->option),
                        [-$default['step'], -(++$sequence)],
                    );
                }
            }

            if ($node instanceof Node) {
                $node->pending--;
                $failure = $node->stuck() ? $this->stalled($node) : null;

                if ($failure instanceof Failure) {
                    return new Result($failure, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
                }
            }

            if ($this->rules->satisfied()) {
                return new Result($this->unreachable() ?? $this->rules->missingBug(), count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }
        }

        $complete = ! $bounded && array_diff_key($frontier, $this->seen) === [];
        $failure = $this->unreachable() ?? $this->rules->missingBug() ?? $this->unlive($graph, $complete);

        return new Result($failure, count($this->seen), $depth, microtime(true) - $started, $complete, $paths, notes: $failure instanceof Failure ? [] : $this->coverage->notes($this->walks instanceof Walks));
    }

    private function extend(Graph $graph, Item $item, Outcome $outcome, Observed $observed): void
    {
        $registers = $outcome->status === Status::Boundary || ! $outcome->cut;

        if ($registers && ! $graph->has($observed->state)) {
            $graph->add(implode(',', $outcome->taken), $outcome->taken, $observed);
        }

        if ($item->node === null) {
            if ($registers) {
                $graph->begin($observed->state);
            }

            return;
        }

        $graph->connect($item->node, $item->option, $observed->state, $outcome->taken);
    }

    private function unlive(?Graph $graph, bool $complete): ?Failure
    {
        $rule = array_values($this->spec->liveness())[0] ?? null;

        if (! $rule instanceof Rule) {
            return null;
        }

        $lasso = $graph instanceof Graph ? (new Checker($graph, $this->spec))->counterexample() : null;

        if ($lasso instanceof Lasso) {
            return $this->looping($lasso);
        }

        return $complete ? null : new Failure(FailureKind::Undecided, [], $rule, maxSteps: $this->maxSteps);
    }

    private function looping(Lasso $lasso): Failure
    {
        $edges = $lasso->edges();
        $player = new self($this->spec, $this->store, count($edges) + 1, $this->guard, runs: $this->runs);
        $outcome = $player->play($this->run(array_merge(...array_map(fn (Edge $edge): array => $edge->tail, $edges))));

        return new Failure(FailureKind::LivenessBroken, $outcome->steps, $lasso->property->rule, loop: count($lasso->prefix), advice: $lasso->advice);
    }

    private function unreachable(): ?Failure
    {
        if ($this->reached || ! array_any($this->spec->calls, fn (CallSpec $call): bool => $call->exact)) {
            return null;
        }

        return new Failure(FailureKind::CountsUnreachable, [], exactCalls: $this->exactCalls(), maxSteps: $this->maxSteps);
    }

    /**
     * @return array<string, int>
     */
    private function exactCalls(): array
    {
        $calls = [];

        foreach ($this->spec->calls as $call) {
            if ($call->exact && $call->limit !== null) {
                $calls[$call->method] = $call->limit;
            }
        }

        return $calls;
    }

    private function stalled(Node $node): ?Failure
    {
        if (! $this->reduces()) {
            return $this->stalledAt($node, $node->taken);
        }

        $probe = $this->run($node->taken);
        $this->play($probe);

        foreach ($this->symmetry->group() as $permutation) {
            $prefix = $node->taken;

            foreach ($probe->trail() as [$position, $options]) {
                $prefix[$position] = $this->symmetry->position($permutation, $options, $prefix[$position]) ?? throw new LogicException('A call has no counterpart under the permutation.');
            }

            $failure = $this->stalledAt($node, array_values($prefix));

            if ($failure instanceof Failure) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $prefix
     */
    private function stalledAt(Node $node, array $prefix): ?Failure
    {
        $outcome = $this->play($this->run($prefix), function (Store $store, array $steps, array $triggered, array $counts) use ($node): ?Failure {
            if ($this->need($counts) > 0) {
                return null;
            }

            $stall = $this->spec->firstRule(RuleKind::Stall);

            if ($stall instanceof Rule && $stall->check instanceof Closure && (bool) ($stall->check)($store->subject())) {
                return $this->rules->end($steps, $triggered);
            }

            if ($stall instanceof Rule) {
                return new Failure(FailureKind::Stalled, $steps, $stall, stalledCalls: $node->options);
            }

            return $this->rules->end($steps, $triggered);
        });

        return $outcome->failure;
    }

    /**
     * @param  array<int, int>  $counts
     * @return array<int, int>
     */
    private function limited(array $counts): array
    {
        return array_filter($counts, fn (int $call): bool => $this->spec->calls[$call]->limit !== null, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  array<int, int>  $counts
     * @return list<Option>
     */
    private function available(array $counts, int $taken): array
    {
        $remaining = $this->maxSteps - $taken - 1;
        $calls = array_values(array_filter($this->options, fn (Option $option): bool => $this->fits($option, $counts, $remaining)));

        return $this->need($counts) > $remaining ? $calls : [...$calls, ...array_map(Option::job(...), $this->store->jobs())];
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function trimmed(array $counts, int $taken): bool
    {
        $remaining = $this->maxSteps - $taken - 1;

        return ($this->need($counts) > $remaining && $this->store->jobs() !== [])
            || array_any($this->options, fn (Option $option): bool => ! $option->limitReached($counts[$option->call]) && ! $this->fits($option, $counts, $remaining));
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function fits(Option $option, array $counts, int $remaining): bool
    {
        if ($option->limitReached($counts[$option->call])) {
            return false;
        }

        $after = $counts;
        $after[$option->call]++;

        return $this->need($after) <= $remaining;
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function need(array $counts): int
    {
        $need = 0;

        foreach ($this->spec->calls as $index => $call) {
            if ($call->exact && $call->limit !== null) {
                $need += max(0, $call->limit - $counts[$index]);
            }
        }

        return $need;
    }

    /**
     * @param  list<Step>  $steps
     */
    private function thrown(Throwable $e, Run $run, array $steps): Outcome
    {
        if ($e instanceof Deadlock) {
            return $this->outcome(Status::Failed, $run, $steps, failure: new Failure(FailureKind::Deadlocked, $steps));
        }

        if ($e instanceof Pruned) {
            return $this->outcome(Status::Pruned, $run, $steps);
        }

        if ($this->spec->isRefusal($e)) {
            return $this->outcome(Status::Refused, $run, $steps);
        }

        $file = $e->getFile();
        $line = $e->getLine();

        foreach ($run->fakeCalls() as $call) {
            if ($call->outcome === $e) {
                $file = $call->file;
                $line = $call->line;
            }
        }

        return $this->outcome(Status::Failed, $run, $steps, failure: new Failure(FailureKind::Unexpected, $steps, exception: $e, file: $file, line: $line));
    }

    /**
     * @param  list<Step>  $steps
     * @param  list<array{method: string, arguments: list<mixed>}>  $options
     */
    private function outcome(Status $status, Run $run, array $steps, array $options = [], string $fingerprint = '', ?Failure $failure = null, bool $cut = false, ?Observed $observed = null, ?State $state = null): Outcome
    {
        return new Outcome($status, $run->taken(), $run->defaults(), $steps, $options, $fingerprint, $failure, $cut, $observed, $state);
    }

    /**
     * @return array<int, object>
     */
    private function imagesOf(object $subject): array
    {
        if (! $this->reduces()) {
            return [];
        }

        return array_map(fn (Permutation $permutation): object => Rebuilt::of($subject, $permutation), array_slice($this->symmetry->group(), 1, null, true));
    }

    private function permuted(Run $run, int $index): Outcome
    {
        $permutation = $this->symmetry->group()[$index];
        $prefix = $run->taken();

        foreach ($run->trail() as [$position, $options]) {
            $prefix[$position] = $this->symmetry->position($permutation, $options, $prefix[$position]) ?? throw new LogicException('A call has no counterpart under the permutation.');
        }

        $replay = $this->play($this->run(array_values($prefix)));

        if ($replay->status === Status::Failed) {
            return $replay;
        }

        $failure = new Failure(FailureKind::NotAlike, $replay->steps, detail: sprintf('%s are not alike: the same calls with them swapped do not reach the state where the rule fails.', Symmetry::listed($permutation->moved())));

        return $this->outcome(Status::Failed, $run, $replay->steps, failure: $failure);
    }

    private function assertStartsAlike(Outcome $root): void
    {
        if (! $root->state instanceof State) {
            return;
        }

        $permutation = $this->symmetry->mover($root->state);

        if ($permutation instanceof Permutation) {
            throw new LogicException(sprintf('alike() needs its values to start the same, but swapping %s changes the starting state: %s.', Symmetry::listed($permutation->moved()), implode(', ', $this->symmetry->differences($permutation, $root->state))));
        }
    }

    private function reduces(): bool
    {
        return $this->symmetry->reduces() && ! $this->walks instanceof Walks;
    }

    /**
     * @param  array<int, int>  $counts
     * @param  array<int, bool>  $triggered
     * @param  array<int, array<int, bool>>  $triggeredBy
     */
    private function stateOf(array $counts, array $triggered, array $triggeredBy): State
    {
        $triggers = [];

        foreach ([$triggered, ...array_values($triggeredBy)] as $index => $vector) {
            ksort($vector);
            $triggers[$index] = $vector;
        }

        return new State($this->store->form(), json_encode($this->limited($counts), JSON_THROW_ON_ERROR), array_filter($triggers) === [] ? [] : $triggers);
    }

    /**
     * @param  list<int>  $prefix
     */
    private function probe(array $prefix): Outcome
    {
        $this->comparing = true;

        try {
            $run = $this->run($prefix);
            $outcome = $this->play($run);
            $this->coverage->absorb($run);

            return $outcome;
        } finally {
            $this->comparing = false;
        }
    }

    /**
     * @param  list<Option>  $options
     * @param  array<int, int>  $counts
     * @param  array<int, bool>  $triggered
     */
    private function observed(array $options, array $counts, array $triggered): ?Observed
    {
        if ($this->walks instanceof Walks || ! $this->rules->watchesLiveness()) {
            return null;
        }

        return new Observed($this->fingerprintOf($counts, $triggered), $this->rules->observe(), array_map(fn (Option $option): Action => $option->action(), $options));
    }

    /**
     * @param  array<int, int>  $counts
     * @param  array<int, bool>  $triggered
     * @param  array<int, array<int, bool>>  $triggeredBy
     */
    private function fingerprintOf(array $counts, array $triggered, ?State $state = null, array $triggeredBy = []): string
    {
        if ($this->reduces()) {
            return $this->symmetry->canonical($state ?? $this->stateOf($counts, $triggered, $triggeredBy));
        }

        return md5($this->store->fingerprint().json_encode([$this->limited($counts), $triggered]));
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function hasMore(array $counts): bool
    {
        return $this->store->jobs() !== [] || array_any($this->options, fn (Option $option): bool => ! $option->limitReached($counts[$option->call]));
    }
}
