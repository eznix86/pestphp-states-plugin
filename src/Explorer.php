<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Database\Pruned;
use Eznix86\PestStates\Report\Trace;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\Snapshot;
use Eznix86\PestStates\Store\Store;
use Eznix86\PestStates\Support\Name;
use ReflectionClass;
use SplPriorityQueue;
use Throwable;

final class Explorer
{
    /**
     * @var list<array{id: int, call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}>
     */
    private array $options = [];

    /**
     * @var array<int, Failure>
     */
    private array $bugs = [];

    private readonly bool $needsBefore;

    private bool $reached = false;

    private bool $trimmed = false;

    /**
     * @var array<int, true>
     */
    private array $offered = [];

    /**
     * @var array<int, true>
     */
    private array $allowed = [];

    /**
     * @var array<string, array<int, true>>
     */
    private array $reachedOutcomes = [];

    /**
     * @var array<string, true>
     */
    private array $seen = [];

    public function __construct(
        private readonly Spec $spec,
        private readonly Store $store,
        private readonly int $maxSteps,
        private readonly int $maxStates = Settings::DEFAULT_MAX_STATES,
        private readonly ?Walks $walks = null,
    ) {
        foreach ($spec->calls as $call => $callSpec) {
            foreach ($callSpec->combinations() as $arguments) {
                $this->options[] = ['id' => count($this->options), 'call' => $call, 'arguments' => $arguments, 'job' => null];
            }
        }

        $this->needsBefore = array_filter($spec->rules, fn (Rule $rule): bool => $rule->isBeforeAfter()) !== [];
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
    public function replay(Run $run, ?Closure $atBoundary = null): Outcome
    {
        $this->store->start($this->spec, $run);

        $steps = [];
        $counts = array_fill(0, count($this->spec->calls), 0);
        $triggered = [];
        $previous = $this->store->snapshot();

        $this->trigger($triggered);

        while (true) {
            $available = $this->available($counts, count($steps));

            foreach ($available as $candidate) {
                $this->offered[$candidate['id']] = true;
            }

            $this->reached = $this->reached || $this->need($counts) === 0;

            $capped = count($steps) >= $this->maxSteps;

            if ($capped || $available === []) {
                $cut = $this->hasMore($counts);
                $fingerprint = $cut && ! $this->walks instanceof Walks ? $this->fingerprintOf($counts, $triggered) : '';

                if ($this->need($counts) > 0) {
                    return $this->outcome(Status::Unmet, $run, $steps, fingerprint: $fingerprint, cut: $cut);
                }

                $failure = $capped && ($this->walks instanceof Walks ? $cut : isset($this->seen[$fingerprint])) ? null : $this->checkEnd($steps, $triggered);

                return $this->outcome($failure instanceof Failure ? Status::Failed : Status::PathEnd, $run, $steps, fingerprint: $fingerprint, failure: $failure, cut: $cut);
            }

            if ($run->exhausted()) {
                $failure = $atBoundary?->__invoke($this->store, $steps, $triggered, $counts);

                return $this->outcome(
                    $failure instanceof Failure ? Status::Failed : Status::Boundary,
                    $run,
                    $steps,
                    options: array_map($this->described(...), $available),
                    fingerprint: $this->fingerprintOf($counts, $triggered),
                    failure: $failure,
                    cut: $this->trimmed,
                );
            }

            $option = $available[$run->chooseCall($available)];
            $step = $this->step($option, $counts);
            $steps[] = $step;
            $run->beginStep();

            if ($this->spec->times !== []) {
                $step->time = $run->chooseText('time', $this->spec->times);
            }

            $before = $this->needsBefore ? $this->store->copy() : null;

            try {
                $this->store->call($step);
            } catch (Throwable $e) {
                $step->fakeCalls = $run->fakeCalls();

                return $this->thrown($e, $run, $steps);
            }

            $this->allowed[$option['id']] = true;
            $step->fakeCalls = $run->fakeCalls();
            $current = $this->store->snapshot();
            $step->changes = array_diff_assoc($current, $previous) + array_fill_keys(array_diff(array_keys($previous), array_keys($current)), 'unset');
            $previous = $current;

            $failure = $this->checkNever($steps, $before);

            if ($failure instanceof Failure) {
                return $this->outcome(Status::Failed, $run, $steps, failure: $failure);
            }

            $this->trigger($triggered);
        }
    }

    private function walk(float $started, Walks $walks): Result
    {
        $random = $walks->randomizer();
        $depth = 0;
        $done = 0;

        while ($done < $walks->count) {
            $run = new RandomRun($random);
            $outcome = $this->replay($run);
            $this->absorb($run);
            $done++;
            $depth = max($depth, count($outcome->steps));

            if ($outcome->status === Status::Failed) {
                return new Result($outcome->failure, $done, $depth, microtime(true) - $started, paths: $done, seed: $walks->seed);
            }

            if ($this->satisfied()) {
                break;
            }
        }

        $failure = $this->unreachable() ?? $this->missingBug();

        return new Result($failure, $done, $depth, microtime(true) - $started, paths: $done, seed: $walks->seed, notes: $failure instanceof Failure ? [] : $this->notes());
    }

    private function search(float $started): Result
    {
        $queue = new SplPriorityQueue;
        $sequence = 0;
        $queue->insert(new Item([]), [0, 0]);

        $nodes = [];
        $frontier = [];
        $bounded = false;
        $paths = 0;
        $depth = 0;

        while (! $queue->isEmpty()) {
            /** @var Item $item */
            $item = $queue->extract();
            $run = new Run($item->prefix);
            $outcome = $this->replay($run);
            $this->absorb($run);
            $paths++;
            $node = $item->node === null ? null : $nodes[$item->node];

            if ($outcome->status === Status::Failed) {
                return new Result($outcome->failure, count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }

            $depth = max($depth, count($outcome->steps));

            if ($outcome->status !== Status::Refused && $outcome->status !== Status::Pruned) {
                $node?->accept($item->option);
            }

            if ($outcome->cut && $outcome->status !== Status::Boundary) {
                $frontier[$outcome->fingerprint] = true;
            }

            if ($outcome->status === Status::Boundary && ! isset($this->seen[$outcome->fingerprint])) {
                $this->seen[$outcome->fingerprint] = true;
                $bounded = $bounded || $outcome->cut;
                $this->guardSize(count($this->seen), $depth);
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

            if ($this->satisfied()) {
                return new Result($this->unreachable() ?? $this->missingBug(), count($this->seen), $depth, microtime(true) - $started, paths: $paths);
            }
        }

        $complete = ! $bounded && array_diff_key($frontier, $this->seen) === [];
        $failure = $this->unreachable() ?? $this->missingBug();

        return new Result($failure, count($this->seen), $depth, microtime(true) - $started, $complete, $paths, notes: $failure instanceof Failure ? [] : $this->notes());
    }

    private function absorb(Run $run): void
    {
        foreach ($run->reachedOutcomes() as $label => $indexes) {
            foreach (array_keys($indexes) as $index) {
                $this->reachedOutcomes[$label][$index] = true;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function notes(): array
    {
        $refused = [];
        $unoffered = [];

        foreach ($this->options as $option) {
            if (isset($this->allowed[$option['id']])) {
                continue;
            }

            $label = Trace::call($this->spec->calls[$option['call']]->method, $option['arguments']);

            if (isset($this->offered[$option['id']])) {
                $refused[] = $label;
            } else {
                $unoffered[] = $label;
            }
        }

        return array_values(array_filter([
            $refused === [] ? null : 'Calls never allowed, always refused: '.self::listed($refused),
            $unoffered === [] ? null : 'Calls never offered: '.self::listed($unoffered),
            ($unreached = $this->unreachedOutcomes()) === [] ? null : 'Fake outcomes never reached: '.self::listed($unreached),
            $this->walks instanceof Walks && $this->firstRule(RuleKind::Stall) instanceof Rule ? 'toNeverStall() is not checked with --random.' : null,
        ]));
    }

    /**
     * @return list<string>
     */
    private function unreachedOutcomes(): array
    {
        $snapshot = new Snapshot;
        $subject = is_string($this->spec->subject) ? $this->spec->subject : null;
        $unreached = [];

        $methods = [
            ...array_merge(...array_map(fn (FakeSpec $fake): array => array_map(fn (FakeMethod $method): array => [$fake->class, $method], $fake->methods), $this->spec->fakes)),
            ...array_map(fn (FakeMethod $method): array => [$subject ?? '', $method], $subject === null ? [] : $this->spec->helpers),
        ];

        foreach ($methods as [$class, $method]) {
            $label = Run::label($class, $method->name);

            foreach ($method->outcomes as $index => $outcome) {
                if (! isset($this->reachedOutcomes[$label][$index])) {
                    $unreached[] = sprintf('%s::%s → %s', Name::short($class), $method->name, $outcome instanceof Throwable ? (new ReflectionClass($outcome))->getShortName() : $snapshot->short($outcome));
                }
            }
        }

        return $unreached;
    }

    /**
     * @param  list<string>  $items
     */
    private static function listed(array $items): string
    {
        $items = array_values(array_unique($items));

        return count($items) > 8 ? implode(', ', array_slice($items, 0, 8)).sprintf(' and %d more', count($items) - 8) : implode(', ', $items);
    }

    private function guardSize(int $states, int $depth): void
    {
        if ($states > $this->maxStates) {
            throw StateSpaceTooLarge::byStates($states, $depth, $this->maxStates);
        }

        $ceiling = Settings::memoryCeiling();
        $used = memory_get_usage();

        if ($ceiling !== null && $used > $ceiling) {
            throw StateSpaceTooLarge::byMemory($states, $depth, $used, (int) ($ceiling / Settings::MEMORY_SHARE));
        }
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
        $outcome = $this->replay(new Run($node->taken), function (Store $store, array $steps, array $triggered, array $counts) use ($node): ?Failure {
            if ($this->need($counts) > 0) {
                return null;
            }

            $stall = $this->firstRule(RuleKind::Stall);

            if ($stall instanceof Rule && $stall->check instanceof Closure && (bool) ($stall->check)($store->subject())) {
                return $this->checkEnd($steps, $triggered);
            }

            if ($stall instanceof Rule) {
                return new Failure(FailureKind::Stalled, $steps, $stall, stalledCalls: $node->options);
            }

            return $this->checkEnd($steps, $triggered);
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

    private function satisfied(): bool
    {
        $negated = array_filter($this->spec->rules, fn (Rule $rule): bool => $rule->negated);

        return $negated !== []
            && count($negated) === count($this->bugs)
            && count($negated) === count($this->spec->rules);
    }

    private function missingBug(): ?Failure
    {
        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->negated && ! isset($this->bugs[$index])) {
                return new Failure(FailureKind::BugNotFound, [], $rule);
            }
        }

        return null;
    }

    private function firstRule(RuleKind $kind): ?Rule
    {
        foreach ($this->spec->rules as $rule) {
            if ($rule->kind === $kind) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * @param  array{id: int, call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}  $option
     * @param  array<int, int>  $counts
     */
    private function step(array $option, array &$counts): Step
    {
        if ($option['job'] !== null) {
            return new Step('job', [], job: $option['job']['class'], label: $option['job']['label'], position: $option['job']['position']);
        }

        $counts[$option['call']]++;
        $callSpec = $this->spec->calls[$option['call']];

        return new Step($callSpec->method, $option['arguments'], times: $callSpec->concurrent);
    }

    /**
     * @param  array{id: int, call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}  $option
     * @return array{method: string, arguments: list<mixed>}
     */
    private function described(array $option): array
    {
        if ($option['job'] !== null) {
            return ['method' => 'job', 'arguments' => [$option['job']['class'], $option['job']['position'], $option['job']['label']]];
        }

        return ['method' => $this->spec->calls[$option['call']]->method, 'arguments' => $option['arguments']];
    }

    /**
     * @param  array<int, int>  $counts
     * @return list<array{id: int, call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}>
     */
    private function available(array $counts, int $taken): array
    {
        $remaining = $this->maxSteps - $taken - 1;
        $this->trimmed = false;

        $calls = array_values(array_filter(
            $this->options,
            function (array $option) use ($counts, $remaining): bool {
                $call = $this->spec->calls[$option['call']];

                if ($call->limit !== null && $counts[$option['call']] >= $call->limit) {
                    return false;
                }

                $after = $counts;
                $after[$option['call']]++;

                if ($this->need($after) > $remaining) {
                    $this->trimmed = true;

                    return false;
                }

                return true;
            },
        ));

        if ($this->need($counts) > $remaining) {
            $this->trimmed = $this->trimmed || $this->store->jobs() !== [];

            return $calls;
        }

        foreach ($this->store->jobs() as $job) {
            $calls[] = ['id' => -1, 'call' => -1, 'arguments' => [], 'job' => $job];
        }

        return $calls;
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
    private function checkNever(array $steps, ?object $before): ?Failure
    {
        $subject = $this->store->subject();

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

            $lastStep = end($steps);
            $lastCall = $lastStep === false ? false : end($lastStep->fakeCalls);
            $site = $lastCall === false ? null : $lastCall;
            $failure = new Failure(FailureKind::RuleBroken, $steps, $rule, file: $site?->file, line: $site?->line);

            if (! $rule->negated) {
                return $failure;
            }

            $this->bugs[$index] = $failure;
        }

        return null;
    }

    /**
     * @param  list<Step>  $steps
     * @param  array<int, bool>  $triggered
     */
    private function checkEnd(array $steps, array $triggered): ?Failure
    {
        $subject = $this->store->subject();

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
     */
    private function trigger(array &$triggered): void
    {
        foreach ($this->spec->rules as $index => $rule) {
            if ($rule->kind === RuleKind::EndUp && $rule->when instanceof Closure && (bool) ($rule->when)($this->store->subject())) {
                $triggered[$index] = true;
            }
        }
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
    private function outcome(Status $status, Run $run, array $steps, array $options = [], string $fingerprint = '', ?Failure $failure = null, bool $cut = false): Outcome
    {
        return new Outcome($status, $run->taken(), $run->defaults(), $steps, $options, $fingerprint, $failure, $cut);
    }

    /**
     * @param  array<int, int>  $counts
     * @param  array<int, bool>  $triggered
     */
    private function fingerprintOf(array $counts, array $triggered): string
    {
        return md5($this->store->fingerprint().json_encode([$this->limited($counts), $triggered]));
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function hasMore(array $counts): bool
    {
        return $this->store->jobs() !== [] || array_any(
            $this->options,
            fn (array $option): bool => $this->spec->calls[$option['call']]->limit === null || $counts[$option['call']] < $this->spec->calls[$option['call']]->limit,
        );
    }
}
