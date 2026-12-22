<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Rewind;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Holder;
use Eznix86\PestStates\Tests\Fixtures\Roster;
use Illuminate\Support\Collection;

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

it('puts back a collection that was pushed to, not only the property that holds it', function () {
    $roster = new Roster;
    $roster->add('ann');
    $rewind = new Rewind([$roster]);

    $roster->add('bob');
    $rewind->restore();

    expect($roster->count())->toBe(1);
});

it('keeps a service that a singleton of your code holds, and does not copy it', function () {
    $holder = new class
    {
        public ArrayObject $list;
    };
    $holder->list = new ArrayObject([1]);
    $list = $holder->list;
    $rewind = new Rewind([$holder]);

    $list->append(2);
    $rewind->restore();

    expect($holder->list)->toBe($list)->and($list->getArrayCopy())->toBe([1, 2]);
});

it('puts back the properties of an object of a vendor package without copying what they hold', function () {
    $item = new stdClass;
    $collection = new Collection([$item]);
    $rewind = new Rewind([$collection]);

    $collection->push('another');
    $rewind->restore();

    expect($collection->all())->toHaveCount(1)->and($collection->all()[0])->toBe($item);
});

it('puts back the nested objects of a property that cannot be serialized', function () {
    $owner = new class
    {
        public ?Holder $holder = null;
    };
    $owner->holder = new Holder;
    $rewind = new Rewind([$owner]);

    $owner->holder->bump();
    $rewind->restore();

    expect($owner->holder->counter->count())->toBe(0);
});
