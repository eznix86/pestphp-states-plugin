<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Node
{
    public int $pending;

    /**
     * @var array<int, int>
     */
    public array $accepted = [];

    /**
     * @param  list<int>  $taken
     * @param  list<array{method: string, arguments: list<mixed>}>  $options
     */
    public function __construct(
        public readonly array $taken,
        public readonly array $options,
    ) {
        $this->pending = count($options);
    }

    public function accept(int $option): void
    {
        $this->accepted[$option] = ($this->accepted[$option] ?? 0) + 1;
    }

    public function stuck(): bool
    {
        return $this->pending === 0 && $this->options !== [] && $this->accepted === [];
    }
}
