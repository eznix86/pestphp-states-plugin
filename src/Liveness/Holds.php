<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final readonly class Holds
{
    public function __construct(public bool $when, public bool $check) {}
}
