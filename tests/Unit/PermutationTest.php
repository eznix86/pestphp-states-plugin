<?php

declare(strict_types=1);

use Eznix86\PestStates\Symmetry\Permutation;

function swap(int|string $a, int|string $b): Permutation
{
    return new Permutation([[$a, $b], [$b, $a]]);
}

it('swaps strings and ints as values, and keeps their type', function () {
    expect(swap('a', 'b')->image('a'))->toBe('b')
        ->and(swap('a', 'b')->image('c'))->toBe('c')
        ->and(swap(1, 2)->image(1))->toBe(2)
        ->and(swap(1, 2)->image('1'))->toBe('1')
        ->and(swap(1, 2)->image(3))->toBe(3);
});

it('leaves a value that is not a string or an int as it is', function (mixed $value) {
    expect(swap('a', 'b')->image($value))->toBe($value);
})->with([null, true, 1.5]);

it('swaps the keys of an array and its values in place, and keeps their order', function () {
    $image = swap('lamp1', 'lamp2')->image(['lamp1' => 'lamp2', 'lamp2' => 'x', 'lamp3' => ['lamp1' => 1]]);

    expect($image)->toBe(['lamp2' => 'lamp1', 'lamp1' => 'x', 'lamp3' => ['lamp2' => 1]])
        ->and(array_keys($image))->toBe(['lamp2', 'lamp1', 'lamp3']);
});

it('swaps an int key like an int value', function () {
    $image = swap(1, 2)->image([1 => 'x', 2 => 'y', 5 => 'z']);

    expect($image)->toBe([2 => 'x', 1 => 'y', 5 => 'z'])->and(array_keys($image))->toBe([2, 1, 5]);
});

it('maps a key the way PHP stores it, and a value by its type', function () {
    expect(swap(1, 2)->key('1'))->toBe(2)->and(swap('1', '2')->key(1))->toBe('2')
        ->and(swap('a', 'b')->key('c'))->toBe('c')
        ->and(swap(1, 2)->value('1'))->toBe('1')
        ->and(swap(1, 2)->value(2))->toBe(1)
        ->and(swap('a', 'b')->value('b'))->toBe('a');
});

it('applies one permutation and then another', function () {
    $first = new Permutation([['a', 'b'], ['b', 'c'], ['c', 'a']]);
    $second = swap('a', 'b');

    expect($first->then($second)->image('a'))->toBe('a')
        ->and($first->then($second)->image('b'))->toBe('c')
        ->and($first->then($second)->moved())->toBe(['b', 'c']);
});

it('tells two permutations apart by their signature', function () {
    expect(swap('a', 'b')->signature())->toBe(swap('a', 'b')->signature())
        ->and(swap('a', 'b')->signature())->not->toBe(swap('a', 'c')->signature());
});

it('keeps the order of the values in a list', function () {
    expect(swap('a', 'b')->image(['a', 'b', 'a']))->toBe(['b', 'a', 'b']);
});

it('does not swap the property names of an object', function () {
    expect(swap('a', 'b')->image(['#class' => 'a', 'a' => 'b', 'b' => 'a']))->toBe(['#class' => 'b', 'a' => 'a', 'b' => 'b']);
});

it('lists the values it moves and not the ones it keeps', function () {
    $permutation = new Permutation([['a', 'b'], ['b', 'a'], ['c', 'c']]);

    expect($permutation->moved())->toBe(['a', 'b'])->and($permutation->weight())->toBe(2)
        ->and((new Permutation([['a', 'a']]))->weight())->toBe(0);
});
