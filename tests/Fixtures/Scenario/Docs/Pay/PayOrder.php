<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Pay;

use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

final readonly class PayOrder
{
    public function __construct(private PaymentGateway $gateway) {}

    public function handle(Order $order, int $amount): void
    {
        if (! in_array($order->status, ['pending', 'unknown'], true)) {
            throw new NotAllowed;
        }

        Payment::query()->create(['order_id' => $order->id, 'amount' => $amount]);

        try {
            $result = $this->gateway->charge($amount, 'order-'.$order->id);
        } catch (TimeoutException) {
            $order->update(['status' => 'unknown']);

            return;
        }

        $order->update(['status' => $result === 'ok' ? 'paid' : 'declined']);
    }
}
