<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final readonly class Edge
{
    /**
     * @param  list<int>  $tail
     */
    public function __construct(public string $from, public string $to, public Action $action, public array $tail) {}
}
