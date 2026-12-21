<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Registry;
use Illuminate\Support\Str;

afterEach(function () {
    Registry::$count = 0;
    Registry::$entries = [];
});

it('stays the same while nothing changes', function () {
    $state = new SharedState([]);

    expect($state->fingerprint())->toBe($state->fingerprint());
});

it('changes when a static of your code changes, and goes back when it does', function () {
    $state = new SharedState([]);
    $before = $state->fingerprint();

    Registry::$entries[] = 'a';
    $changed = $state->fingerprint();
    Registry::$entries = [];

    expect($changed)->not->toBe($before)->and($state->fingerprint())->toBe($before);
});

it('tells apart two values of the same static', function () {
    $state = new SharedState([]);

    Registry::$count = 1;
    $one = $state->fingerprint();
    Registry::$count = 2;

    expect($state->fingerprint())->not->toBe($one);
});

it('ignores the statics of vendor code', function () {
    $state = new SharedState([]);
    $before = $state->fingerprint();

    Str::snake('SomeNewWord'.uniqid());

    expect($state->fingerprint())->toBe($before);
});

it('changes when a singleton of your code changes', function () {
    $counter = new Counter;
    $state = new SharedState(['counter' => $counter]);
    $before = $state->fingerprint();

    $counter->increment();

    expect($state->fingerprint())->not->toBe($before);
});

it('ignores the singletons of vendor code', function () {
    $list = new ArrayObject;
    $state = new SharedState(['list' => $list, 'closure' => fn () => 1]);
    $before = $state->fingerprint();

    $list->append('a');

    expect($state->fingerprint())->toBe($before);
});
