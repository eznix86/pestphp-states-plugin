<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Step;

final class Rep
{
    /**
     * @var array<int, array<string, Outcome>>|null
     */
    public ?array $children = null;

    /**
     * @param  list<int>  $taken
     * @param  list<array{method: string, arguments: list<mixed>}>  $options
     * @param  list<Step>  $steps
     */
    public function __construct(
        public readonly array $taken,
        public readonly array $options,
        public readonly State $state,
        public readonly array $steps,
    ) {}
}
