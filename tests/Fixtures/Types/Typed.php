<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Types;

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Illuminate\Database\Eloquent\Collection;

function wantsOrder(?Order $order): void {}

/**
 * @param  Collection<int, Order>  $orders
 */
function wantsOrders(Collection $orders): void {}

function typed(State $state): void
{
    wantsOrder($state->row(Order::class, 1));
    wantsOrders($state->rows(Order::class));
}
