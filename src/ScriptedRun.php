<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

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

        if (is_int($entry)) {
            return $entry;
        }

        foreach ($available as $index => $option) {
            $job = $option['job'] ?? null;

            if (is_array($job) && $job['class'] === $entry['class'] && $job['position'] === $entry['position']) {
                return $index;
            }
        }

        throw new LogicException(sprintf('No pending job [%s] to run at this step.', $entry['class']));
    }

    /**
     * {@inheritDoc}
     */
    public function choose(string $label, array $options): mixed
    {
        if ($label === 'time') {
            return in_array($this->time, $options, true) ? $this->time : $options[0];
        }

        if ($label === 'schedule') {
            $event = $this->events[$this->eventCursor++] ?? null;

            return in_array($event, $options, true) ? $event : $options[0];
        }

        $queue = $this->outcomes[$label] ?? $options;
        $outcome = count($queue) > 1 ? array_shift($queue) : $queue[0];
        $this->outcomes[$label] = $queue;

        return $outcome;
    }
}
