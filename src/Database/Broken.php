<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Eznix86\PestStates\Result\Failure;
use RuntimeException;

final class Broken extends RuntimeException
{
    public function __construct(public readonly Failure $failure)
    {
        parent::__construct('A rule broke on a state that other requests could see.');
    }
}
