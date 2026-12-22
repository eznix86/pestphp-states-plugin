<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

final readonly class State
{
    /**
     * @param  array<array-key, mixed>  $form
     * @param  array<int, array<int, bool>>  $triggers
     */
    public function __construct(public array $form, public string $extra, public array $triggers = []) {}

    public function raw(): string
    {
        return md5(serialize([$this->form, $this->triggers]).$this->extra);
    }
}
