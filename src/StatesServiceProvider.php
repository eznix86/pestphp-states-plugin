<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Console\MakeStateTest;
use Illuminate\Support\ServiceProvider;

final class StatesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([MakeStateTest::class]);
        }
    }
}
