<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Result\Failure;

final readonly class Item
{
    /**
     * @param  list<int>  $prefix
     */
    public function __construct(
        public array $prefix,
        public ?string $node = null,
        public int $option = 0,
        public ?Failure $verdict = null,
    ) {}
}
