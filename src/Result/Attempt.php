<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final readonly class Attempt
{
    /**
     * @param  list<Step>  $steps
     */
    public function __construct(
        public ?Failure $failure,
        public array $steps,
        public ?string $drift = null,
    ) {}
}
