<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Rewind;
use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Store\Touches;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

function ambient(?Touches $touches = null): SharedState
{
    config(['session.driver' => 'array', 'cache.default' => 'array']);

    return new SharedState(['cache' => app('cache'), 'session' => app('session')], $touches ?? new Touches);
}

it('sees a value put in the array cache, and not a read', function () {
    $state = ambient();
    Cache::put('known', 1);
    $before = $state->fingerprint();

    Cache::get('known');
    Cache::has('absent');
    $afterReads = $state->fingerprint();
    Cache::put('known', 2);

    expect($afterReads)->toBe($before)->and($state->fingerprint())->not->toBe($before);
});

it('sees a value put in the session, and not a read', function () {
    $state = ambient();
    session()->put('known', 1);
    $before = $state->fingerprint();

    session()->get('known');
    session()->has('absent');
    $afterReads = $state->fingerprint();
    session()->put('known', 2);

    expect($afterReads)->toBe($before)->and($state->fingerprint())->not->toBe($before);
});

it('sees a counter moved by the rate limiter', function () {
    $state = ambient();
    $before = $state->fingerprint();

    RateLimiter::hit('known');

    expect($state->fingerprint())->not->toBe($before);
});

it('changes when a cache event was counted', function () {
    $touches = new Touches;
    $state = ambient($touches);
    $before = $state->fingerprint();

    $touches->count++;

    expect($state->fingerprint())->not->toBe($before);
});

it('puts back the cache and the session of a path when it rewinds them', function () {
    $state = ambient();
    Cache::put('known', 1);
    session()->put('known', 1);
    $rewind = new Rewind($state->tracked());
    $before = $state->fingerprint();

    Cache::put('known', 2);
    Cache::put('another', 1);
    session()->put('known', 2);
    $changed = $state->fingerprint();
    $rewind->restore();

    expect($changed)->not->toBe($before)->and($state->fingerprint())->toBe($before)->and(Cache::get('known'))->toBe(1)->and(session()->get('known'))->toBe(1);
});
