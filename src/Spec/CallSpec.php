<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

final class CallSpec
{
    public ?int $limit = null;

    public bool $exact = false;

    public int $concurrent = 1;

    /**
     * @param  list<list<mixed>>  $argumentOptions  one list of candidate values per argument
     */
    public function __construct(
        public readonly string $method,
        public array $argumentOptions = [],
    ) {}

    /**
     * @return list<list<mixed>>
     */
    public function combinations(): array
    {
        $combinations = [[]];

        foreach ($this->argumentOptions as $options) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($options as $option) {
                    $next[] = [...$combination, $option];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }
}
