<?php

declare(strict_types=1);

use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\DatabaseStore;
use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

function startedStore(): DatabaseStore
{
    config(['session.driver' => 'array', 'cache.default' => 'array']);

    $spec = new Spec(Counter::class);
    $spec->calls = [new CallSpec('increment')];
    $store = new DatabaseStore;
    $store->start($spec, new Run);

    return $store;
}

beforeEach(function () {
    $this->store = null;
});

afterEach(function () {
    $this->store?->stop();
});

it('sees a value put in the array cache, and not a read', function () {
    $this->store = startedStore();
    Cache::put('known', 1);
    $before = $this->store->fingerprint();

    Cache::get('known');
    Cache::has('absent');
    $afterReads = $this->store->fingerprint();
    Cache::put('known', 2);

    expect($afterReads)->toBe($before)->and($this->store->fingerprint())->not->toBe($before);
});

it('sees a value put in the session, and not a read', function () {
    $this->store = startedStore();
    session()->put('known', 1);
    $before = $this->store->fingerprint();

    session()->get('known');
    session()->has('absent');
    $afterReads = $this->store->fingerprint();
    session()->put('known', 2);

    expect($afterReads)->toBe($before)->and($this->store->fingerprint())->not->toBe($before);
});

it('sees a counter moved by the rate limiter', function () {
    $this->store = startedStore();
    $before = $this->store->fingerprint();

    RateLimiter::hit('known');

    expect($this->store->fingerprint())->not->toBe($before);
});

it('puts back the cache and the session of a path when the store stops', function () {
    Cache::put('known', 1);
    session()->put('known', 1);
    $this->store = startedStore();

    Cache::put('known', 2);
    Cache::put('another', 1);
    session()->put('known', 2);
    $this->store->stop();

    expect(Cache::get('known'))->toBe(1)->and(Cache::has('another'))->toBeFalse()->and(session()->get('known'))->toBe(1);
});

it('tracks the singletons of your code, the cache and session managers, their in-memory stores and the session handler', function () {
    config(['session.driver' => 'array', 'cache.default' => 'array']);
    $counter = new Counter;
    Cache::put('known', 1);
    session()->put('known', 1);
    $state = new SharedState(['counter' => $counter, 'list' => new ArrayObject, 'cache' => app('cache'), 'session' => app('session')]);

    $tracked = $state->tracked();

    expect($tracked)->toContain($counter)
        ->toContain(app('cache'))
        ->toContain(app('session'))
        ->toContain(Cache::getStore())
        ->toContain(session()->driver())
        ->toContain(session()->driver()->getHandler())
        ->toHaveCount(6);
});

it('tracks no store it cannot look into', function () {
    config(['cache.default' => 'file', 'cache.stores.file.path' => sys_get_temp_dir()]);
    Cache::get('absent');
    $state = new SharedState(['cache' => app('cache')]);

    expect($state->tracked())->toBe([app('cache')]);
});
