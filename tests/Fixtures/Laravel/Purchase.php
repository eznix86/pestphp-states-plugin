<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Database\Eloquent\Model;

final class Purchase extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
