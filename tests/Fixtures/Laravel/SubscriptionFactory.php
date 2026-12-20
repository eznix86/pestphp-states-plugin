<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
final class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['status' => 'trial', 'access' => true, 'period' => 0, 'trial_ends_at' => '2026-01-10 00:00:00'];
    }

    public function trialing(): self
    {
        return $this->state(['status' => 'trial']);
    }

    public function active(): self
    {
        return $this->state(['status' => 'active']);
    }
}
