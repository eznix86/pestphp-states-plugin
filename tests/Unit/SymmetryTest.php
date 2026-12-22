<?php

declare(strict_types=1);

use Eznix86\PestStates\Option;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeMethod;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Symmetry\Permutation;
use Eznix86\PestStates\Symmetry\State;
use Eznix86\PestStates\Symmetry\Symmetry;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

function symmetry(array ...$groups): Symmetry
{
    $spec = new Spec(Wallet::class);
    $spec->alike = $groups;

    return Symmetry::of($spec);
}

function stateOf(array $lit, string $extra = '', array $triggers = []): State
{
    return new State(['lit' => $lit], $extra, $triggers);
}

it('does not reduce when nothing is alike', function () {
    expect(symmetry()->reduces())->toBeFalse()
        ->and(symmetry(['a', 'b'])->reduces())->toBeTrue();
});

it('lists the identity first and the permutations that move fewer values before the others', function () {
    $moved = array_map(fn (Permutation $permutation): int => $permutation->weight(), symmetry(['a', 'b', 'c'])->group());

    expect($moved)->toBe([0, 2, 2, 2, 3, 3]);
});

it('gives mirror states the same canonical form and other states another', function () {
    $symmetry = symmetry(['a', 'b', 'c']);

    expect($symmetry->canonical(stateOf(['a'])))->toBe($symmetry->canonical(stateOf(['c'])))
        ->and($symmetry->canonical(stateOf(['a', 'b'])))->toBe($symmetry->canonical(stateOf(['c', 'a'])))
        ->and($symmetry->canonical(stateOf(['a', 'b'])))->not->toBe($symmetry->canonical(stateOf(['a'])))
        ->and($symmetry->canonical(stateOf(['a', 'a'])))->not->toBe($symmetry->canonical(stateOf(['a', 'b'])));
});

it('does not merge two maps that hold the same entries in another order', function () {
    $symmetry = symmetry(['a', 'b', 'c']);
    $map = fn (array $entries): State => new State(['line' => $entries], '');

    expect($symmetry->canonical($map(['a' => 1, 'b' => 2, 'c' => 3])))->not->toBe($symmetry->canonical($map(['a' => 1, 'c' => 3, 'b' => 2])))
        ->and($symmetry->canonical($map(['a' => 1, 'b' => 2, 'c' => 3])))->toBe($symmetry->canonical($map(['b' => 1, 'a' => 2, 'c' => 3])));
});

it('keeps the extra part of a state out of the permutations', function () {
    $symmetry = symmetry(['a', 'b']);

    expect($symmetry->canonical(stateOf(['a'], 'x')))->not->toBe($symmetry->canonical(stateOf(['b'], 'y')));
});

it('moves the triggers of a state along with its mirror', function () {
    $symmetry = symmetry(['a', 'b']);
    $triggered = stateOf(['a'], '', [0 => [0 => true], 1 => []]);

    expect($symmetry->canonical($triggered))->toBe($symmetry->canonical(stateOf(['b'], '', [0 => [], 1 => [0 => true]])))
        ->and($symmetry->canonical($triggered))->not->toBe($symmetry->canonical(stateOf(['b'], '', [0 => [0 => true], 1 => []])))
        ->and($symmetry->mirrored($symmetry->group()[1], $triggered, stateOf(['b'], '', [0 => [], 1 => [0 => true]])))->toBeTrue()
        ->and($symmetry->mirrored($symmetry->group()[1], $triggered, stateOf(['b'], '', [0 => [0 => true], 1 => []])))->toBeFalse()
        ->and($symmetry->stabilizer(stateOf([], '', [0 => [0 => true], 1 => [0 => true]])))->toHaveCount(1)
        ->and($symmetry->stabilizer(stateOf([], '', [0 => [0 => true], 1 => []])))->toBe([]);
});

it('finds the permutation that maps a state to its mirror', function () {
    $symmetry = symmetry(['a', 'b', 'c']);
    $permutation = $symmetry->mapping(stateOf(['a']), stateOf(['c']));

    expect($permutation->moved())->toBe(['a', 'c'])
        ->and($symmetry->mirrored($permutation, stateOf(['a']), stateOf(['c'])))->toBeTrue()
        ->and($symmetry->mirrored($permutation, stateOf(['a']), stateOf(['b'])))->toBeFalse();
});

it('refuses to map two states that are not mirrors', function () {
    expect(fn () => symmetry(['a', 'b'])->mapping(stateOf(['a']), stateOf(['a', 'b'])))
        ->toThrow(LogicException::class, 'Two states with the same canonical form are not mirrors of each other.');
});

it('finds the permutations that leave a state as it is', function () {
    $symmetry = symmetry(['a', 'b', 'c']);

    expect(array_map(fn (Permutation $permutation): array => $permutation->moved(), $symmetry->stabilizer(stateOf(['a']))))->toBe([['b', 'c']])
        ->and($symmetry->stabilizer(stateOf([])))->toHaveCount(5)
        ->and($symmetry->stabilizer(stateOf(['a', 'b'])))->toBe([]);
});

it('permutes each list apart from the others', function () {
    $symmetry = symmetry(['a', 'b'], [1, 2, 3]);

    expect($symmetry->stabilizer(stateOf([])))->toHaveCount(11)
        ->and($symmetry->arguments(new Permutation([['a', 'b'], ['b', 'a']]), ['a', 1, null]))->toBe(['b', 1, null]);
});

it('finds a permutation that changes the starting state and says what it changes', function () {
    $symmetry = symmetry(['a', 'b']);

    expect($symmetry->mover(stateOf([])))->toBeNull()
        ->and($symmetry->mover(stateOf(['a']))?->moved())->toBe(['a', 'b'])
        ->and($symmetry->differences($symmetry->group()[1], stateOf(['a'])))->toBe(["lit: ['a'] becomes ['b']"]);
});

it('says what changes in a subject, a clock and shared state', function () {
    $symmetry = symmetry(['a', 'b']);
    $state = new State(['subject' => ['owner' => 'a', 'count' => 1], 'clock' => null, 'shared' => 'a'], '');

    expect($symmetry->differences($symmetry->group()[1], $state))->toBe(["owner: 'a' becomes 'b'", "shared: 'a' becomes 'b'"]);
});

it('finds where a call goes under a permutation', function () {
    $spec = new Spec(Wallet::class);
    $spec->calls[] = $call = new CallSpec('go');
    $call->argumentOptions = [['a', 'b', 'c']];
    $options = Option::allOf($spec);
    $symmetry = symmetry(['a', 'b', 'c']);

    expect($symmetry->position(new Permutation([['a', 'c'], ['b', 'b'], ['c', 'a']]), $options, 0))->toBe(2)
        ->and($symmetry->position(new Permutation([['a', 'c'], ['b', 'b'], ['c', 'a']]), $options, 1))->toBe(1)
        ->and($symmetry->position(new Permutation([['a', 'x']]), $options, 0))->toBeNull();
});

it('says how many values are listed', function () {
    expect(Symmetry::listed(['a']))->toBe("'a'")
        ->and(Symmetry::listed(['a', 2]))->toBe("'a' and 2")
        ->and(Symmetry::listed(['a', 'b', 'c']))->toBe("'a', 'b' and 'c'");
});

it('refuses a list that makes more than 720 permutations', function () {
    expect(fn () => symmetry(['a', 'b', 'c', 'd', 'e', 'f', 'g']))->toThrow(LogicException::class, 'alike() supports at most 720 permutations')
        ->and(symmetry(['a', 'b', 'c', 'd', 'e', 'f'])->reduces())->toBeTrue()
        ->and(fn () => symmetry(['a', 'b', 'c', 'd', 'e'], ['f', 'g', 'h', 'i']))->toThrow(LogicException::class, 'alike() supports at most 720 permutations');
});

it('refuses a list that is only in part of an argument list', function () {
    $spec = new Spec(Wallet::class);
    $spec->alike = [['a', 'b']];
    $spec->calls[] = $call = new CallSpec('pay');
    $call->argumentOptions = [['a', 'c']];

    expect(fn () => Symmetry::of($spec))->toThrow(LogicException::class, "alike() on 'a' and 'b' needs every list that holds one of its values to hold all of them, but canReceive('pay') has only some.");

    $call->argumentOptions = [['a', 'b', 'c'], ['x']];

    expect(Symmetry::of($spec)->reduces())->toBeTrue();
});

it('refuses alike next to shouldReceive() on the subject', function () {
    $spec = new Spec(Wallet::class);
    $spec->alike = [['a', 'b']];
    $spec->helpers[] = new FakeMethod('pay');

    expect(fn () => Symmetry::of($spec))->toThrow(LogicException::class, 'alike() does not work with shouldReceive() on the subject yet.');

    $spec->alike = [];

    expect(Symmetry::of($spec)->reduces())->toBeFalse();
});

it('gives every permutation of every list its own place in the group', function () {
    $group = symmetry(['a', 'b'], [1, 2, 3])->group();

    expect($group)->toHaveCount(12)
        ->and(array_unique(array_map(fn (Permutation $permutation): string => $permutation->signature(), $group)))->toHaveCount(12);
});

it('gives states that differ in their triggers or their extra part another raw form', function () {
    $raw = stateOf(['a'], 'x', [0 => [0 => true]])->raw();

    expect(stateOf(['a'], 'x', [0 => [0 => true]])->raw())->toBe($raw)
        ->and(stateOf(['a'], 'x', [0 => []])->raw())->not->toBe($raw)
        ->and(stateOf(['a'], 'y', [0 => [0 => true]])->raw())->not->toBe($raw)
        ->and(stateOf(['b'], 'x', [0 => [0 => true]])->raw())->not->toBe($raw);
});
