<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Types;

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;

function wantsPayment(?Payment $payment): void {}

function untyped(State $state): void
{
    wantsPayment($state->row(Order::class, 1));
}
