<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

final class Customer extends Model
{
    use Notifiable;

    public $timestamps = false;

    protected $guarded = [];
}
