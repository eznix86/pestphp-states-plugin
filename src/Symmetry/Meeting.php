<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\Outcome;

final readonly class Meeting
{
    /**
     * @param  list<Outcome>  $failing
     */
    public function __construct(public array $failing = [], public ?Failure $verdict = null) {}
}
