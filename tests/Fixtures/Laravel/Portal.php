<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

final class Portal
{
    public static int $turn = 0;

    public function __construct(private readonly CurrentTenant $tenant) {}

    public function enter(): void
    {
        if (self::$turn++ % 2 === 0) {
            $this->tenant->id = 7;
            Purchase::query()->count();

            return;
        }

        Purchase::query()->create(['product_id' => $this->tenant->id]);
    }
}
