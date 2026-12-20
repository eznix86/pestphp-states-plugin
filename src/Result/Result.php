<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final readonly class Result
{
    public function __construct(
        public ?Failure $failure,
        public int $states,
        public int $steps,
        public float $seconds,
    ) {}
}
