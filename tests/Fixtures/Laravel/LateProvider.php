<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

final class LateProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton('late', fn (): Tally => new Tally);
    }

    /**
     * @return list<string>
     */
    public function provides(): array
    {
        return ['late'];
    }
}
