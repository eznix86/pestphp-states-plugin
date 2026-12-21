<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

final class Visits
{
    private int $seen = 0;

    public function visit(): void
    {
        $this->seen++;
        Purchase::query()->create(['product_id' => $this->seen]);
    }

    public function register(): void
    {
        app(Tally::class)->hit();
        Purchase::query()->create(['product_id' => app(Tally::class)->count()]);
    }
}
