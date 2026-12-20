<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
final class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['status' => 'pending'];
    }

    public function withPayment(): self
    {
        return $this->afterCreating(fn (Order $order) => $order->payments()->create(['amount' => 5]));
    }

    public function pending(): self
    {
        return $this->state(['status' => 'pending']);
    }
}
