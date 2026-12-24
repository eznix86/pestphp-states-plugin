<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Store\Store;

final class Pass
{
    private ?object $subject = null;

    private bool $read = false;

    private ?State $state = null;

    public function __construct(private readonly Store $store) {}

    public function subject(): ?object
    {
        if (! $this->read) {
            $this->subject = $this->store->current();
            $this->read = true;
        }

        return $this->subject;
    }

    public function state(): State
    {
        return $this->state ??= $this->store->state();
    }
}
