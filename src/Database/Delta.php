<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final readonly class Delta
{
    /**
     * @param  list<array<string, mixed>>  $removed
     * @param  list<array<string, mixed>>  $added
     */
    public function __construct(
        public string $table,
        public array $removed,
        public array $added,
    ) {}

    public function empty(): bool
    {
        return $this->removed === [] && $this->added === [];
    }
}
