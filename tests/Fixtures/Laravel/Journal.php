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
}
