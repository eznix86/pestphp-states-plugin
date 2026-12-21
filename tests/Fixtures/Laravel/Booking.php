<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Booking
{
    public static int $turn = 0;

    public function reserve(): void
    {
        $loses = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($loses): void {
            $purchase = Purchase::query()->create(['product_id' => 1]);
            Purchase::query()->count();

            if ($loses) {
                throw new OutOfStock;
            }

            Purchase::query()->whereKey($purchase->id)->update(['product_id' => 2]);
        });
    }
}
