<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

final readonly class Entry
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public string $name,
        public int $states,
        public int $steps,
        public float $seconds,
        public bool $complete,
        public ?int $seed = null,
        public array $notes = [],
    ) {}

    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        [$name, $states, $steps, $seconds, $complete, $seed, $notes] = [$data['name'] ?? null, $data['states'] ?? null, $data['steps'] ?? null, $data['seconds'] ?? null, $data['complete'] ?? null, $data['seed'] ?? null, $data['notes'] ?? null];

        if (! is_string($name) || ! is_int($states) || ! is_int($steps) || ! is_float($seconds) || ! is_bool($complete) || ! is_int($seed) && $seed !== null || ! is_array($notes)) {
            return null;
        }

        return new self($name, $states, $steps, $seconds, $complete, $seed, array_values(array_filter($notes, is_string(...))));
    }

    /**
     * @return array{name: string, states: int, steps: int, seconds: float, complete: bool, seed: int|null, notes: list<string>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'states' => $this->states, 'steps' => $this->steps, 'seconds' => $this->seconds, 'complete' => $this->complete, 'seed' => $this->seed, 'notes' => $this->notes];
    }
}
