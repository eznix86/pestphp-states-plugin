<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Liveness;

final readonly class Lasso
{
    /**
     * @param  list<Edge>  $prefix
     * @param  list<Edge>  $cycle
     */
    public function __construct(public Property $property, public array $prefix, public array $cycle, public ?string $advice = null) {}

    /**
     * @return list<Edge>
     */
    public function edges(): array
    {
        return [...$this->prefix, ...$this->cycle];
    }
}
