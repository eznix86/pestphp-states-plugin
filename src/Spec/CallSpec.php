<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

final class CallSpec
{
    public ?int $limit = null;

    public bool $exact = false;

    public int $concurrent = 1;

    public ?string $with = null;

    /**
     * @param  list<list<mixed>>  $argumentOptions
     */
    public function __construct(
        public readonly string $method,
        public array $argumentOptions = [],
    ) {}

    public function races(): bool
    {
        return $this->concurrent > 1 || $this->with !== null;
    }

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
