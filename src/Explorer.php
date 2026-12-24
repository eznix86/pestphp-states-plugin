<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Database\Broken;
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

    private bool $reached = false;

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

        while (true) {
            $available = $this->available($counts, count($steps));
            $this->coverage->offer($available);
            $this->reached = $this->reached || $this->need($counts) === 0;

            $capped = count($steps) >= $this->maxSteps;

            if ($capped || $available === []) {
                $cut = $this->hasMore($counts);
                $fingerprint = $cut && ! $this->walks instanceof Walks ? $this->fingerprintOf($counts, $triggered) : ''; // @pest-mutate-ignore: InstanceOfToFalse,EmptyStringToNotEmpty

                if ($this->need($counts) > 0) {
                    return $this->outcome(Status::Unmet, $run, $steps, fingerprint: $fingerprint, cut: $cut);
                }

                $failure = $capped && ($this->walks instanceof Walks ? $cut : isset($this->seen[$fingerprint])) ? null : $this->rules->end($steps, $triggered);

                return $this->outcome($failure instanceof Failure ? Status::Failed : Status::PathEnd, $run, $steps, fingerprint: $fingerprint, failure: $failure, cut: $cut, observed: $this->observed([], $counts, $triggered));
            }

            if ($run->exhausted()) {
                $failure = $atBoundary?->__invoke($this->store, $steps, $triggered, $counts);

                return $this->outcome(
                    $failure instanceof Failure ? Status::Failed : Status::Boundary,
                    $run,
                    $steps,
                    options: array_map(fn (Option $option): array => $option->described(), $available),
                    fingerprint: $this->fingerprintOf($counts, $triggered),
                    failure: $failure,
                    cut: $this->trimmed($counts, count($steps)),
                    observed: $this->observed($available, $counts, $triggered),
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

            $before = $this->rules->before();
            $fingerprint = $this->spec->mayThrow === [] ? null : $this->store->fingerprint();
            $moved = false;
            $atCommit = $step->times > 1 && $this->rules->watchesCommits() ? $this->atCommit($run, $steps, $step, $previous, $before) : null;

            try {
                $this->store->call($step, $atCommit);
            } catch (Throwable $e) {
                $this->record($step, $run);
                $moved = $fingerprint !== null && $this->isRefusal($e) && $fingerprint !== $this->store->fingerprint();

                if (! $moved) {
                    return $this->thrown($e, $run, $steps);
                }
            }

            if (! $moved) {
                $this->coverage->allow($option);
            }

            $this->record($step, $run);
            $previous = $this->describe($step, $previous);

            $failure = $this->rules->never($steps, $before) ?? $this->rules->step($steps, $step, $before);

            if ($failure instanceof Failure) {
                return $this->outcome(Status::Failed, $run, $steps, failure: $failure);
            }

            $triggered = $this->rules->trigger($triggered);
        }
    }

    private function record(Step $step, Run $run): void
    {
        $step->fakeCalls = $run->fakeCalls();
        $step->writeSite = $this->store->lastWrite();
    }

    private function isRefusal(Throwable $e): bool
    {
        return ! $e instanceof Deadlock && ! $e instanceof Pruned && ! $e instanceof Broken && $this->spec->isRefusal($e);
    }

    /**
     * @param  list<Step>  $steps
     * @param  array<string, string>  $previous
     * @return Closure(): void
     */
    private function atCommit(Run $run, array $steps, Step $step, array $previous, Before $before): Closure
    {
        $last = $previous;

        return function () use ($run, $steps, $step, $previous, &$before, &$last): void {
            $this->record($step, $run);
            $failure = $this->rules->never($steps, $before);
            $failure ??= $this->rules->step($steps, $step, $before);

            if ($failure instanceof Failure) {
                $this->describe($step, $failure->kind === FailureKind::StepBroken ? $last : $previous);

                throw new Broken($failure);
            }

            if ($this->rules->needsBefore()) {
                $before = $this->rules->before();
                $last = $this->store->snapshot();
            }
        };
    }

    /**
     * @param  array<string, string>  $previous
     * @return array<string, string>
     */
    private function describe(Step $step, array $previous): array
    {
        $current = $this->store->snapshot();
        $step->changes = array_diff_assoc($current, $previous) + array_fill_keys(array_diff(array_keys($previous), array_keys($current)), 'unset');
        $step->was = $previous;

        return $current;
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

        return new Result($failure, $done, $depth, microtime(true) - $started, paths: $done, seed: $walks->seed, notes: $failure instanceof Failure ? [] : $this->coverage->notes(true, $this->store->unwatchedWrites()));
    }

    private function search(float $started): Result
    {
        $queue = new SplPriorityQueue;
        $queue->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $sequence = 0;
        $shortest = null;
        $queue->insert(new Item([]), [0, 0]); // @pest-mutate-ignore: RemoveArrayItem

        $nodes = [];
        $graph = $this->rules->watchesLiveness() ? new Graph : null;
        $frontier = [];
        $bounded = false;
        $paths = 0;
        $depth = 0;

        while (! $queue->isEmpty()) {
            /** @var array{data: Item, priority: array{int, int}} $next */
            $next = $queue->extract();

            if ($shortest instanceof Failure && $next['priority'][0] < -count($shortest->steps)) {
                break; // @pest-mutate-ignore: BreakToContinue
            }

            $item = $next['data'];
            $run = $this->run($item->prefix);
            $outcome = $this->play($run);
            $this->coverage->absorb($run);
            $paths += $outcome->status === Status::Pruned ? 0 : 1;
            $node = $item->node === null ? null : $nodes[$item->node];

            if ($outcome->status === Status::Failed && ! $this->racing($outcome)) {
                return new Result($outcome->failure, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }

            if ($outcome->failure instanceof Failure) {
                $shortest = $this->shorter($shortest, $outcome->failure);
            }

            $depth = max($depth, count($outcome->steps));

            if ($outcome->status !== Status::Refused && $outcome->status !== Status::Pruned) {
                $node?->accept($item->option);
            }

            if ($outcome->cut && $outcome->status !== Status::Boundary) {
                $frontier[$outcome->fingerprint] = true; // @pest-mutate-ignore: TrueToFalse
            }

            if ($graph instanceof Graph && $outcome->observed instanceof Observed) {
                $this->extend($graph, $item, $outcome, $outcome->observed);
            }

            if ($outcome->status === Status::Boundary && ! isset($this->seen[$outcome->fingerprint])) {
                $this->seen[$outcome->fingerprint] = true; // @pest-mutate-ignore: TrueToFalse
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
                    if ($node instanceof Node) { // @pest-mutate-ignore: InstanceOfToTrue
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

            if ($this->rules->satisfied() && ! $this->unreachable() instanceof Failure) {
                return new Result(null, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }
        }

        if ($shortest instanceof Failure) {
            return new Result($shortest, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
        }

        $complete = ! $bounded && array_diff_key($frontier, $this->seen) === [];
        $failure = $this->unreachable() ?? $this->rules->missingBug() ?? $this->unlive($graph, $complete);

        return new Result($failure, count($this->seen), $depth, microtime(true) - $started, $complete, $paths, notes: $failure instanceof Failure ? [] : $this->coverage->notes(false, $this->store->unwatchedWrites()));
    }

    private function racing(Outcome $outcome): bool
    {
        $steps = $outcome->steps;
        $last = end($steps);

        return $outcome->failure instanceof Failure // @pest-mutate-ignore: InstanceOfToTrue
            && in_array($outcome->failure->kind, [FailureKind::RuleBroken, FailureKind::StepBroken], true)
            && $last instanceof Step // @pest-mutate-ignore: InstanceOfToTrue
            && $last->times > 1;
    }

    private function shorter(?Failure $known, Failure $found): Failure
    {
        $queries = fn (Failure $failure): int => array_sum(array_map(fn (Step $step): int => count($step->queries), $failure->steps));

        return $known instanceof Failure && $queries($known) <= $queries($found) ? $known : $found;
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
        $player = new self($this->spec, $this->store, max($this->maxSteps, count($edges)), $this->guard, runs: $this->runs);
        $outcome = $player->play($this->run(array_merge(...array_map(fn (Edge $edge): array => $edge->tail, $edges))));

        return new Failure(FailureKind::LivenessBroken, $outcome->steps, $lasso->property->rule, loop: count($lasso->prefix), advice: $lasso->advice);
    }

    private function unreachable(): ?Failure
    {
        if ($this->reached || ! array_any($this->spec->calls, fn (CallSpec $call): bool => $call->exact)) {
            return null;
        }

        return new Failure(FailureKind::CountsUnreachable, [], exactCalls: $this->exactCalls(), maxSteps: $this->maxSteps, refused: $this->coverage->refusedCalls());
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
        $outcome = $this->play($this->run($node->taken), function (Store $store, array $steps, array $triggered, array $counts) use ($node): ?Failure {
            if ($this->need($counts) > 0) {
                return null;
            }

            $stall = $this->spec->firstRule(RuleKind::Stall);

            if ($stall instanceof Rule && $stall->check instanceof Closure && $this->rules->holds($stall->check)) {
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
                $need += max(0, $call->limit - $counts[$index]); // @pest-mutate-ignore: DecrementInteger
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

        if ($e instanceof Broken) {
            return $this->outcome(Status::Failed, $run, $steps, failure: $e->failure);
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
    private function outcome(Status $status, Run $run, array $steps, array $options = [], string $fingerprint = '', ?Failure $failure = null, bool $cut = false, ?Observed $observed = null): Outcome // @pest-mutate-ignore: EmptyStringToNotEmpty
    {
        return new Outcome($status, $run->taken(), $run->defaults(), $steps, $options, $fingerprint, $failure, $cut, $observed);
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
     */
    private function fingerprintOf(array $counts, array $triggered): string
    {
        return md5($this->store->fingerprint().json_encode([$this->limited($counts), $triggered])); // @pest-mutate-ignore: ConcatSwitchSides,UnwrapMd5
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function hasMore(array $counts): bool
    {
        return $this->store->jobs() !== [] || array_any($this->options, fn (Option $option): bool => ! $option->limitReached($counts[$option->call]));
    }
}
