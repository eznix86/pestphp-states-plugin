<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Race;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;

final class ShopScenario implements Scenario
{
    public function start(): void
    {
        Product::query()->create(['id' => 1, 'stock' => 1]);
    }

    public function purchase(): void
    {
        Product::query()->findOrFail(1)->purchase();
    }
}
