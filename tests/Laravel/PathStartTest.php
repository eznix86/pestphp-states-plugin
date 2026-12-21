<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Visits;
use Illuminate\Support\Facades\Cache;

it('does not show the cache writes of one path to the next', function () {
    Cache::get('resolved before the exploration');

    expect(Visits::class)
        ->canReceive('mark')->with([1, 2])->once()
        ->watching(Purchase::class)
        ->toNever(fn (Visits $visits) => Purchase::query()->where('product_id', 2)->exists());
});

it('starts every path with what the test put in the cache', function () {
    Cache::put('seed', 7);

    expect(Visits::class)
        ->canReceive('seed')->with(['forget', 'read'])->once()
        ->watching(Purchase::class)
        ->toNever(fn (Visits $visits) => Purchase::query()->where('product_id', '!=', 7)->exists());
});
