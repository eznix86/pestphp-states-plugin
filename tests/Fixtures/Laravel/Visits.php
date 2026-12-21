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

    public function claim(string $kind): void
    {
        $taken = app()->bound('claim');

        match ($kind) {
            'bind' => app()->bind('claim', fn (): bool => true),
            'singleton' => app()->singleton('claim', fn (): bool => true),
            default => app()->instance('claim', true),
        };

        Purchase::query()->create(['product_id' => $taken ? 2 : 1]);
    }

    public function late(): void
    {
        Purchase::query()->create(['product_id' => app('late') instanceof Tally ? 1 : 0]);
    }
}
