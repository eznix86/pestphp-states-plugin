<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures;

use Illuminate\Support\Collection;

final class Roster
{
    /**
     * @var Collection<int, string>
     */
    private Collection $names;

    public function __construct()
    {
        $this->names = new Collection;
    }

    public function add(string $name): void
    {
        $this->names->push($name);
    }

    public function count(): int
    {
        return $this->names->count();
    }
}
