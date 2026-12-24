<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final class Step
{
    /**
     * @param  list<mixed>  $arguments
     * @param  list<FakeCall>  $fakeCalls
     * @param  array<string, string>  $changes
     * @param  array<string, string>  $was
     * @param  list<Query>  $queries
     * @param  list<array{method: string, arguments: list<mixed>}>  $racers
     * @param  array{file: string, line: int}|null  $writeSite
     */
    public function __construct(
        public readonly string $method,
        public readonly array $arguments,
        public array $fakeCalls = [],
        public array $changes = [],
        public array $was = [],
        public readonly int $times = 1,
        public array $queries = [],
        public bool $crashed = false,
        public readonly ?string $job = null,
        public readonly ?string $label = null,
        public ?string $outcome = null,
        public readonly int $position = 0,
        public ?string $time = null,
        public ?string $now = null,
        public readonly array $racers = [],
        public ?array $writeSite = null,
    ) {}

    /**
     * @return array{file: string, line: int}|null
     */
    public function site(): ?array
    {
        $call = end($this->fakeCalls);

        return $this->writeSite ?? ($call === false ? null : ['file' => $call->file, 'line' => $call->line]);
    }

    /**
     * @return array{method: string, arguments: list<mixed>}
     */
    public function request(int $id): array
    {
        return $this->racers[$id - 1] ?? ['method' => $this->method, 'arguments' => $this->arguments];
    }
}
