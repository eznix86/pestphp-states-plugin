<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Report\Export;
use LogicException;

final class ScriptedRun extends Run
{
    private int $position = 0;

    private int $stepIndex = 0;

    private int $eventCursor = 0;

    /**
     * @var list<int>
     */
    private array $events = [];

    /**
     * @var list<string>
     */
    private array $recordedKinds = [];

    /**
     * @var array<int, string>
     */
    private array $offered = [];

    private ?string $time = null;

    private bool $diverged = false;

    private ?int $divergedAt = null;

    /**
     * @var list<array{position: int, count: int}>
     */
    private array $branches = [];

    /**
     * @param  list<int|array{class: string, position: int}>  $script
     * @param  array<string, list<mixed>>  $outcomes
     * @param  list<list<int>>  $schedules
     * @param  list<string|null>  $times
     * @param  array<int, int>  $forced
     * @param  list<list<string>>  $kinds
     */
    public function __construct(private readonly array $script, private array $outcomes, private readonly array $schedules = [], private readonly array $times = [], private readonly array $forced = [], private readonly array $kinds = [], bool $reducible = true)
    {
        parent::__construct(reducible: $reducible);
    }

    public function beginStep(): void
    {
        parent::beginStep();

        $this->time = $this->times[$this->stepIndex] ?? null;
        $this->recordedKinds = $this->kinds[$this->stepIndex] ?? [];
        $this->events = $this->schedules[$this->stepIndex++] ?? [];
        $this->eventCursor = 0;
    }

    public function schedule(array $options, array $kinds): int
    {
        $this->offered = $kinds;

        return parent::schedule($options, $kinds);
    }

    public function reduces(): bool
    {
        return $this->diverged && parent::reduces();
    }

    public function divergedAt(): ?int
    {
        return $this->divergedAt;
    }

    /**
     * @return list<array{position: int, count: int}>
     */
    public function branches(): array
    {
        return $this->branches;
    }

    /**
     * @return array<int, int>
     */
    public function forced(): array
    {
        return $this->forced;
    }

    public function exhausted(): bool
    {
        return $this->position >= count($this->script);
    }

    /**
     * {@inheritDoc}
     */
    public function chooseCall(array $available): int
    {
        $entry = $this->script[$this->position++];
        $index = is_int($entry) ? $this->within('call', $entry, count($available)) : $this->jobIndex($entry, $available);
        $this->record($index, count($available));

        return $index;
    }

    /**
     * {@inheritDoc}
     */
    public function choose(string $label, array $options): mixed
    {
        $index = match ($label) {
            'time' => $this->time === null ? 0 : $this->indexOf($label, $this->time, $options),
            'schedule' => $this->scheduled($options),
            default => $this->indexOf($label, $this->nextOutcome($label, $options), $options),
        };

        $this->record($index, count($options));

        return $options[$index];
    }

    /**
     * @param  array{class: string, position: int}  $job
     * @param  list<Option>  $available
     */
    private function jobIndex(array $job, array $available): int
    {
        foreach ($available as $index => $option) {
            $pending = $option->job;

            if ($pending !== null && $pending['class'] === $job['class'] && $pending['position'] === $job['position']) {
                return $index;
            }
        }

        throw new LogicException(sprintf('No pending job [%s] to run at this step.', $job['class']));
    }

    /**
     * @param  list<mixed>  $options
     */
    private function scheduled(array $options): int
    {
        $forced = $this->forced[$this->cursor()] ?? null;
        $recorded = $this->events[$this->eventCursor] ?? null;
        $kind = $this->recordedKinds[$this->eventCursor++] ?? null;
        $index = $this->diverged || $forced !== null ? false : array_search($recorded, $options, true);

        if (is_int($index) && $this->matches($options[$index], $kind)) {
            return $index;
        }

        $this->diverged = true;
        $this->divergedAt ??= $this->eventCursor;
        $this->branches[] = ['position' => $this->cursor(), 'count' => count($options)];

        return $this->within('schedule', $forced ?? 0, count($options));
    }

    private function matches(mixed $event, ?string $kind): bool
    {
        return $kind === null || ! is_int($event) || ($this->offered[abs($event)] ?? $kind) === $kind;
    }

    /**
     * @param  list<mixed>  $options
     */
    private function nextOutcome(string $label, array $options): mixed
    {
        $queue = $this->outcomes[$label] ?? $options;
        $outcome = count($queue) > 1 ? array_shift($queue) : $queue[0];
        $this->outcomes[$label] = $queue;

        return $outcome;
    }

    /**
     * @param  list<mixed>  $options
     */
    private function indexOf(string $label, mixed $wanted, array $options): int
    {
        $index = array_search($wanted, $options, true);

        return is_int($index) ? $index : throw new LogicException(sprintf('Choice [%s] changed between replays: %s is no longer an option. The subject is not deterministic.', $label, Export::value($wanted)));
    }
}
