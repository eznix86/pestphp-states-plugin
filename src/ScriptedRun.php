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

    private ?string $time = null;

    /**
     * @param  list<int|array{class: string, position: int}>  $script  an option index, or the job to run
     * @param  array<string, list<mixed>>  $outcomes
     * @param  list<list<int>>  $schedules  one list of scheduler events per step
     * @param  list<string|null>  $times  one time per step
     */
    public function __construct(private readonly array $script, private array $outcomes, private readonly array $schedules = [], private readonly array $times = [])
    {
        parent::__construct();
    }

    public function beginStep(): void
    {
        parent::beginStep();

        $this->time = $this->times[$this->stepIndex] ?? null;
        $this->events = $this->schedules[$this->stepIndex++] ?? [];
        $this->eventCursor = 0;
    }

    public function reduces(): bool
    {
        return false;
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
        $index = array_search($this->events[$this->eventCursor++] ?? null, $options, true);

        return is_int($index) ? $index : 0;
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
