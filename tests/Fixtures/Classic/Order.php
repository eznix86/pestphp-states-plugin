<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Order
{
    private bool $paid = false;

    private bool $reminded = false;

    public function pay(): void
    {
        if ($this->paid) {
            throw new NotAllowed;
        }

        $this->paid = true;
    }

    public function remind(): void
    {
        if ($this->paid) {
            throw new NotAllowed;
        }

        $this->reminded = ! $this->reminded;
    }

    public function isReminded(): bool
    {
        return $this->reminded;
    }

    public function isPaid(): bool
    {
        return $this->paid;
    }
}
