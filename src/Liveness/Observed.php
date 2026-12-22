<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final readonly class Observed
{
    /**
     * @param  array<int, Holds>  $holds
     * @param  list<Action>  $actions
     */
    public function __construct(public string $state, public array $holds, public array $actions = []) {}
}
