<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

final class PaymentScenario implements Scenario
{
    public function start(): void
    {
        Order::query()->create(['id' => 1, 'status' => 'pending']);
    }

    public function pay(PaymentGateway $gateway, int $amount): void
    {
        $gateway->charge($amount, 'order-1');
        Order::query()->whereKey(1)->update(['status' => 'paid']);
        Payment::query()->create(['order_id' => 1, 'amount' => $amount]);
    }

    public function settle(): void
    {
        if (Order::query()->find(1)?->status !== 'paid') {
            throw new NotAllowed;
        }
    }

    public function cancel(): void
    {
        Order::query()->whereKey(1)->update(['status' => 'cancelled']);
    }
}
