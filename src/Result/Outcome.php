<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

use Eznix86\PestStates\Liveness\Observed;
use Eznix86\PestStates\Symmetry\State;

final readonly class Outcome
{
    /**
     * @param  list<int>  $taken
     * @param  list<array{position: int, count: int, step: int}>  $defaults
     * @param  list<Step>  $steps
     * @param  list<array{method: string, arguments: list<mixed>}>  $options
     */
    public function __construct(
        public Status $status,
        public array $taken,
        public array $defaults,
        public array $steps,
        public array $options = [],
        public string $fingerprint = '',
        public ?Failure $failure = null,
        public bool $cut = false,
        public ?Observed $observed = null,
        public ?State $state = null,
    ) {}
}
