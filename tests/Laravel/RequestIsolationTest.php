<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\LateProvider;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Tally;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Visits;

function visitsNeverSeenTwice(string $method): Closure
{
    return fn () => expect(Visits::class)
        ->canReceive($method)->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toNever(fn (Visits $visits) => Purchase::query()->where('product_id', '>', 1)->exists());
}

it('gives each request its own copy of the subject', function () {
    visitsNeverSeenTwice('visit')();
});

it('gives each request its own singletons from the container', function () {
    app()->singleton(Tally::class);

    visitsNeverSeenTwice('register')();
});

it('keeps what one request binds in the container away from the others', function (string $kind) {
    expect(Visits::class)
        ->canReceive('claim')->with([$kind])->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toNever(fn (Visits $visits) => Purchase::query()->where('product_id', 2)->exists());
})->with(['bind', 'singleton', 'instance']);

it('lets every request resolve a service the container loads on first use', function () {
    app()->addDeferredServices(['late' => LateProvider::class]);

    expect(Visits::class)
        ->canReceive('late')->concurrently(2)->once()
        ->watching(Purchase::class)
        ->toEndUp(fn (Visits $visits) => Purchase::query()->where('product_id', 1)->count() === 2);
});
