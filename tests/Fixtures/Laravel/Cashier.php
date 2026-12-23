<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Cashier
{
    public function receive(): void
    {
        DB::table('payments')->insert(['order_id' => 1, 'amount' => 5]);
    }

    public function restock(): void
    {
        DB::table('products')->update(['stock' => 1]);
    }

    public function count(): int
    {
        return DB::table('payments')->count();
    }
}
