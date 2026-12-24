<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\InsufficientFunds;

final class TillScenario implements Scenario
{
    public function start(): void
    {
        Till::query()->create(['id' => 1, 'balance' => 10]);
    }

    public function withdraw(int $amount): void
    {
        $till = Till::query()->findOrFail(1);
        $till->update(['balance' => $till->balance - $amount]);

        if ($till->balance < 0) {
            throw new InsufficientFunds;
        }
    }
}
