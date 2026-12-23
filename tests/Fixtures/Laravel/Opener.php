<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Opener
{
    public function __construct()
    {
        DB::table('payments')->insert(['order_id' => 1, 'amount' => 5]);
    }

    public function look(): int
    {
        return DB::table('payments')->count();
    }
}
