<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Rewind;
use Eznix86\PestStates\Tests\Fixtures\Counter;

it('puts the state of an object back as it was when the rewind was made', function () {
    $counter = new Counter;
    $counter->increment();
    $rewind = new Rewind([$counter]);

    $counter->increment();
    $counter->increment();
    $rewind->restore();

    expect($counter->count())->toBe(1);
});

it('puts back every object it was given', function () {
    $first = new Counter;
    $second = new Counter;
    $rewind = new Rewind([$first, $second]);

    $first->increment();
    $second->decrement();
    $rewind->restore();

    expect([$first->count(), $second->count()])->toBe([0, 0]);
});

it('can restore the same state again after another change', function () {
    $counter = new Counter;
    $rewind = new Rewind([$counter]);

    $counter->increment();
    $rewind->restore();
    $counter->increment();
    $counter->increment();
    $rewind->restore();

    expect($counter->count())->toBe(0);
});

it('leaves a readonly property alone', function () {
    $object = new readonly class(5)
    {
        public function __construct(public int $fixed) {}
    };

    (new Rewind([$object]))->restore();

    expect($object->fixed)->toBe(5);
});
