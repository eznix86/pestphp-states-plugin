<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final class Step
{
    /**
     * @param  list<mixed>  $arguments
     * @param  list<FakeCall>  $fakeCalls
     * @param  array<string, string>  $changes
     * @param  list<Query>  $queries
     * @param  list<int>  $schedule
     * @param  list<string>  $kinds
     */
    public function __construct(
        public readonly string $method,
        public readonly array $arguments,
        public array $fakeCalls = [],
        public array $changes = [],
        public readonly int $times = 1,
        public array $queries = [],
        public array $schedule = [],
        public array $kinds = [],
        public bool $crashed = false,
        public readonly ?string $job = null,
        public readonly ?string $label = null,
        public ?string $outcome = null,
        public readonly int $position = 0,
        public ?string $time = null,
        public ?string $now = null,
    ) {}
}
