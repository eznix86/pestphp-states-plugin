<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Journal
{
    public function log(): void
    {
        DB::table('audit_logs')->insert(['amount' => 1]);
    }

    public function attach(): void
    {
        DB::table('attachments')->insert(['content' => 'x']);
    }

    public function rewrite(): void
    {
        DB::statement('with bumped as (select 1 as n) update products set stock = stock + 1 where id = 1');
    }

    public function peek(): void
    {
        DB::select('with seen as (select 1 as n) select n from seen');
    }
}
