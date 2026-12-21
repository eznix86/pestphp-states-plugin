<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Store\Statics;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Latecomer;
use Eznix86\PestStates\Tests\Fixtures\Registry;
use Eznix86\PestStates\Tests\Fixtures\Shelf;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->statics = Statics::save();
});

afterEach(function () {
    $this->statics->restore();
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

it('tells apart a value moved from one static to another', function (Closure $first, Closure $second) {
    $state = new SharedState([]);

    $first();
    $before = $state->fingerprint();
    Registry::$count = 0;
    Registry::$total = 0;
    Shelf::$count = 0;
    $second();

    expect($state->fingerprint())->not->toBe($before);
})->with([
    'in one class' => [fn () => Registry::$count = 1, fn () => Registry::$total = 1],
    'between two classes' => [fn () => Registry::$count = 1, fn () => Shelf::$count = 1],
]);

it('tells apart a value moved from one singleton to another', function () {
    $counter = new Counter;
    $counter->increment();
    $state = new SharedState(['first' => $counter, 'second' => new Counter]);
    $before = $state->fingerprint();

    $swapped = new SharedState(['first' => new Counter, 'second' => $counter]);

    expect($swapped->fingerprint())->not->toBe($before);
});

it('looks at a static without a default only once it holds a value', function () {
    $state = new SharedState([]);
    $before = $state->fingerprint();

    Latecomer::$late = isset(Latecomer::$late) ? Latecomer::$late + 1 : 1;

    expect($state->fingerprint())->not->toBe($before);
});
