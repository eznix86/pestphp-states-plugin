<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

final class Basket
{
    public Tally $tally;

    /**
     * @var list<string>
     */
    public array $items = [];

    public function __construct()
    {
        $this->tally = new Tally;
    }

    public function add(): void
    {
        $this->tally->total++;
        $this->items[] = 'item';
    }
}
