<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Desk
{
    public function charge(): void
    {
        if (! DB::table('orders')->where('status', 'cancelled')->exists()) {
            DB::table('payments')->insert(['order_id' => 1, 'amount' => 5]);
        }
    }

    public function cancel(): void
    {
        if (! DB::table('payments')->exists()) {
            DB::table('orders')->insert(['status' => 'cancelled']);
        }
    }
}
