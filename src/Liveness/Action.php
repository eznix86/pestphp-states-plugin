<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final readonly class Action
{
    public function __construct(public string $key, public string $method, public string $label) {}
}
