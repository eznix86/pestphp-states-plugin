<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Library
{
    public function shelve(): void
    {
        DB::transaction(function (): void {
            $author = DB::table('authors')->insertGetId([]);
            DB::table('books')->insert(['author_id' => $author]);
        });
    }
}
