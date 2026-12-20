<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Ledger
{
    /**
     * @var array{string, int}|null
     */
    private ?array $last = null;

    public function transfer(string $to, int $amount): void
    {
        $this->last = [$to, $amount];
    }

    /**
     * @return array{string, int}|null
     */
    public function last(): ?array
    {
        return $this->last;
    }
}
