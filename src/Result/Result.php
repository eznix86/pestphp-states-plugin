<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final readonly class Result
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public ?Failure $failure,
        public int $states,
        public int $steps,
        public float $seconds,
        public bool $complete = false,
        public int $paths = 0,
        public ?int $seed = null,
        public array $notes = [],
    ) {}
}
