<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Shipment
{
    private bool $packed = false;

    private bool $shipped = false;

    public function pack(): void
    {
        if ($this->packed) {
            throw new NotAllowed;
        }

        $this->packed = true;
    }

    public function ship(): void
    {
        if (! $this->packed) {
            throw new NotAllowed;
        }

        $this->shipped = true;
    }

    public function isPacked(): bool
    {
        return $this->packed;
    }

    public function isShipped(): bool
    {
        return $this->shipped;
    }
}
