<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Database\Deadlock;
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
     * @var list<array{call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}>
     */
    private array $options = [];

    /**
     * @var array<int, Failure>
     */
    private array $bugs = [];

    private readonly bool $needsBefore;

    private bool $reached = false;

    public function __construct(
        private readonly Spec $spec,
        private readonly Store $store,
        private readonly int $maxSteps,
        private readonly int $maxStates = Settings::DEFAULT_MAX_STATES,
    ) {
        foreach ($spec->calls as $call => $callSpec) {
            foreach ($callSpec->combinations() as $arguments) {
                $this->options[] = ['call' => $call, 'arguments' => $arguments, 'job' => null];
            }
        }

        $this->needsBefore = array_filter($spec->rules, fn (Rule $rule): bool => $rule->isBeforeAfter()) !== [];
    }

    public function explore(): Result
    {
        $started = microtime(true);

        try {
            return $this->search($started);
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
            $this->reached = $this->reached || $this->need($counts) === 0;

            if (count($steps) >= $this->maxSteps || $available === []) {
                if ($this->need($counts) > 0) {
                    return $this->outcome(Status::Unmet, $run, $steps);
                }

                $failure = $this->checkEnd($steps, $triggered);

                return $this->outcome($failure instanceof Failure ? Status::Failed : Status::PathEnd, $run, $steps, failure: $failure);
            }

            if ($run->exhausted()) {
                $failure = $atBoundary?->__invoke($this->store, $steps, $triggered, $counts);

                return $this->outcome(
                    $failure instanceof Failure ? Status::Failed : Status::Boundary,
                    $run,
                    $steps,
                    options: array_map($this->described(...), $available),
                    fingerprint: md5($this->store->fingerprint().json_encode([$this->limited($counts), $triggered])),
                    failure: $failure,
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

    private function search(float $started): Result
    {
        $queue = new SplPriorityQueue;
        $sequence = 0;
        $queue->insert(new Item([]), [0, 0]);

        $nodes = [];
        $seen = [];
        $depth = 0;

        while (! $queue->isEmpty()) {
            /** @var Item $item */
            $item = $queue->extract();
            $outcome = $this->replay(new Run($item->prefix));
            $node = $item->node === null ? null : $nodes[$item->node];

            if ($outcome->status === Status::Failed) {
                return new Result($outcome->failure, count($seen), $depth, microtime(true) - $started);
            }

            $depth = max($depth, count($outcome->steps));

            if ($outcome->status !== Status::Refused) {
                $node?->accept($item->option);
            }

            if ($outcome->status === Status::Boundary && ! isset($seen[$outcome->fingerprint])) {
                $seen[$outcome->fingerprint] = true;
                $this->guardSize(count($seen), $depth);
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
                    return new Result($failure, count($seen), $depth, microtime(true) - $started);
                }
            }

            if ($this->satisfied()) {
                break;
            }
        }

        return new Result($this->unreachable() ?? $this->missingBug(), count($seen), $depth, microtime(true) - $started);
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
     * @param  array{call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}  $option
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
     * @param  array{call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}  $option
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
     * @return list<array{call: int, arguments: list<mixed>, job: array{class: string, position: int, label: string}|null}>
     */
    private function available(array $counts, int $taken): array
    {
        $remaining = $this->maxSteps - $taken - 1;

        $calls = array_values(array_filter(
            $this->options,
            function (array $option) use ($counts, $remaining): bool {
                $call = $this->spec->calls[$option['call']];

                if ($call->limit !== null && $counts[$option['call']] >= $call->limit) {
                    return false;
                }

                $after = $counts;
                $after[$option['call']]++;

                return $this->need($after) <= $remaining;
            },
        ));

        if ($this->need($counts) > $remaining) {
            return $calls;
        }

        foreach ($this->store->jobs() as $job) {
            $calls[] = ['call' => -1, 'arguments' => [], 'job' => $job];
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
    private function outcome(Status $status, Run $run, array $steps, array $options = [], string $fingerprint = '', ?Failure $failure = null): Outcome
    {
        return new Outcome($status, $run->taken(), $run->defaults(), $steps, $options, $fingerprint, $failure);
    }
}
