<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Alike\Hall;
use Eznix86\PestStates\Tests\Fixtures\Alike\Room;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Pest\Expectation;

function lamps(int $count): array
{
    return array_slice(['lamp1', 'lamp2', 'lamp3', 'lamp4', 'lamp5'], 0, $count);
}

function alikeIf(Expectation $chain, bool $alike): Expectation
{
    return $alike ? $chain->alike() : $chain;
}

function room(int $count, bool $alike, bool $faulty = false, bool $switchOff = true): Expectation
{
    $chain = expect(Room::class)->with(faulty: $faulty)->canReceive('switchOn')->with(lamps($count));
    $chain = alikeIf($chain, $alike);

    if ($switchOff) {
        $chain = alikeIf($chain->canReceive('switchOff')->with(lamps($count)), $alike);
    }

    return $chain->mayThrow(NotAllowed::class)->maxSteps(7);
}

it('explores one state per number of lit lamps when the lamps are alike', function () {
    room(5, alike: false)->toNever(fn (Room $room) => $room->lit() > 5);
    $without = lastExploration()->states;

    room(5, alike: true)->toNever(fn (Room $room) => $room->lit() > 5);

    expect($without)->toBe(326)->and(lastExploration()->states)->toBe(6);
});

it('gives the same verdict on a path as short with and without alike', function (int $lit, string $headline) {
    $rule = fn (Room $room) => $room->lit() === $lit;

    expect(explorationFailure(fn () => room(5, alike: true)->toNever($rule)))->toContain($headline)
        ->and(explorationFailure(fn () => room(5, alike: false)->toNever($rule)))->toContain($headline);
})->with([
    'two lamps lit' => [2, 'toNever broken, after 2 steps'],
    'three lamps lit' => [3, 'toNever broken, after 3 steps'],
]);

it('checks toEndUp the same way with and without alike', function (bool $alike) {
    expect(explorationFailure(fn () => room(3, $alike, switchOff: false)->toEndUp(fn (Room $room) => $room->lit() === 3)))->toBe('')
        ->and(explorationFailure(fn () => room(3, $alike, switchOff: false)->toEndUp(fn (Room $room) => $room->lit() < 3)))->toContain('toEndUp not true at the end of a path, after 3 steps');
})->with([true, false]);

it('checks toNeverStall the same way with and without alike', function (bool $alike) {
    expect(explorationFailure(fn () => room(3, $alike)->toNeverStall()))->toBe('')
        ->and(explorationFailure(fn () => room(3, $alike, switchOff: false)->toNeverStall()))->toContain('toNeverStall: stuck, after 3 steps');
})->with([true, false]);

it('checks not->toNever the same way with and without alike', function (bool $alike) {
    expect(explorationFailure(fn () => room(3, $alike)->not->toNever(fn (Room $room) => $room->lit() === 2)))->toBe('')
        ->and(explorationFailure(fn () => room(3, $alike)->not->toNever(fn (Room $room) => $room->lit() === 4)))->toContain('not->toNever found no bug');
})->with([true, false]);

it('keeps an exact call count and explores fewer states with alike', function (string $limit, int $without, int $with, int $lit) {
    $exploration = fn (bool $alike, Closure $rule) => explorationFailure(function () use ($alike, $limit, $rule) {
        $switchOn = alikeIf(expect(Room::class)->canReceive('switchOn')->with(lamps(4)), $alike);
        $switchOn = $limit === 'twice' ? $switchOn->twice() : $switchOn->atMost()->times(3);

        alikeIf($switchOn->canReceive('switchOff')->with(lamps(4)), $alike)->atMost()->times(2)->mayThrow(NotAllowed::class)->maxSteps(8)->toNever($rule);
    });

    expect($exploration(false, fn (Room $room) => $room->lit() > 3))->toBe('');
    $unreduced = lastExploration()->states;
    expect($exploration(true, fn (Room $room) => $room->lit() > 3))->toBe('');

    expect($unreduced)->toBe($without)->and(lastExploration()->states)->toBe($with)
        ->and($exploration(true, fn (Room $room) => $room->lit() === $lit))->toContain("after $lit steps")
        ->and($exploration(false, fn (Room $room) => $room->lit() === $lit))->toContain("after $lit steps");
})->with([
    'exactly twice' => ['twice', 22, 5, 2],
    'at most three times' => ['atMost', 59, 8, 3],
]);

it('still reports calls whose exact count cannot be met', function (bool $alike) {
    $message = explorationFailure(fn () => alikeIf(expect(Room::class)->canReceive('switchOn')->with(lamps(2)), $alike)
        ->times(3)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn () => false));

    expect($message)->toContain('call counts cannot be met')->toContain('switchOn() exactly 3 times');
})->with([true, false]);

it('fails when one value behaves differently from the others', function () {
    $message = explorationFailure(fn () => room(3, alike: true, faulty: true)->toNever(fn (Room $room) => $room->lit() > 3));

    expect($message)
        ->toContain('alike() marks values that are not alike, after 2 steps')
        ->toContain("1  switchOn('lamp1')")
        ->toContain("2  switchOn('lamp3')")
        ->toContain("'lamp2' and 'lamp3' are not alike: after switchOn('lamp3') the state is not the mirror of the state after switchOn('lamp2').");
    expect(explorationFailure(fn () => room(3, alike: false, faulty: true)->toNever(fn (Room $room) => $room->lit() > 3)))->toBe('');
});

it('fails when a mirror state behaves differently from the state it mirrors', function () {
    $message = explorationFailure(fn () => alikeIf(expect(Hall::class)->canReceive('switchOn')->with(['lamp1', 'lamp2', 'lamp3']), true)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Hall $hall) => $hall->lit() > 3));

    expect($message)
        ->toContain('alike() marks values that are not alike, after 2 steps')
        ->toContain("1  switchOn('lamp2')")
        ->toContain("'lamp1' and 'lamp2' are not alike: switchOn('lamp3') leads to states that are not mirrors of each other. They start from the states after switchOn('lamp2') and switchOn('lamp1').");
});

it('fails when a call is refused in a mirror state and allowed in the state it mirrors', function () {
    $message = explorationFailure(fn () => alikeIf(expect(Hall::class)->with(refuses: true)->canReceive('switchOn')->with(['lamp1', 'lamp2', 'lamp3']), true)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Hall $hall) => $hall->lit() > 3));

    expect($message)->toContain("'lamp1' and 'lamp2' are not alike: switchOn('lamp3') is allowed in one of the two mirror states and refused in the other.");
});

it('reports the real failure when a mirror state fails before the values can be told apart', function () {
    $message = explorationFailure(fn () => alikeIf(expect(Hall::class)->with(explodes: true)->canReceive('switchOn')->with(['lamp1', 'lamp2', 'lamp3']), true)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Hall $hall) => $hall->lit() > 3));

    expect($message)
        ->toContain('unexpected exception, after 2 steps')
        ->toContain("1  switchOn('lamp2')")
        ->toContain('RuntimeException: boom');
});

function pathOf(string $message): array
{
    preg_match_all("/^\\s+\\d+\\s+(\\w+)\\('(\\w+)'\\)/m", $message, $matches, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [$match[1], $match[2]], $matches);
}

it('checks a rule that names one value on every state and reports a path that really fails', function (Closure $rule) {
    $with = explorationFailure(fn () => room(4, alike: true)->toNever($rule));
    $without = explorationFailure(fn () => room(4, alike: false)->toNever($rule));
    $room = new Room;

    foreach (pathOf($with) as [$call, $lamp]) {
        $room->{$call}($lamp);
    }

    expect($with)->toContain('toNever broken, after 3 steps')
        ->and($without)->toContain('toNever broken, after 3 steps')
        ->and(pathOf($with))->toHaveCount(3)
        ->and($rule($room))->toBeTrue();
})->with([
    'written in the rule' => [fn (Room $room) => $room->isOn('lamp2') && $room->isOn('lamp3') && $room->isOn('lamp4') && ! $room->isOn('lamp1')],
    'behind a method' => [fn (Room $room) => $room->onlyTheOthersAreLit()],
    'behind a class constant' => [fn (Room $room) => ! $room->isOn(Room::FIRST) && $room->lit() === 3],
]);

it('checks a whenever condition that names one value', function (bool $alike) {
    $chain = fn (Closure $check) => explorationFailure(fn () => room(3, $alike, switchOff: false)
        ->whenever(fn (Room $room) => $room->isOn('lamp3') && ! $room->isOn('lamp1'))->toEndUp($check));

    expect($chain(fn (Room $room) => $room->lit() === 3))->toBe('')
        ->and($chain(fn (Room $room) => $room->lit() < 3))->toContain('toEndUp not true at the end of a path, after 3 steps');
})->with([true, false]);

it('checks a stall exception that names one value', function (bool $alike) {
    $stall = fn (Closure $unless) => explorationFailure(fn () => room(3, $alike, switchOff: false)->toNeverStall($unless));

    expect($stall(fn (Room $room) => $room->isOn('lamp1') && $room->isOn('lamp3')))->toBe('')
        ->and($stall(fn (Room $room) => ! $room->isOn('lamp1')))->toContain('toNeverStall: stuck, after 3 steps');
})->with([true, false]);

it('finds a bug that names one value with not->toNever', function (bool $alike) {
    expect(explorationFailure(fn () => room(4, $alike)->not->toNever(fn (Room $room) => $room->onlyTheOthersAreLit())))->toBe('')
        ->and(explorationFailure(fn () => room(3, $alike)->not->toNever(fn (Room $room) => $room->onlyTheOthersAreLit())))->toContain('not->toNever found no bug');
})->with([true, false]);

it('refuses alike when the values do not start the same', function () {
    expect(fn () => alikeIf(expect(Room::class)->with(startOn: 'lamp1')->canReceive('switchOn')->with(lamps(3)), true)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn () => false))->toThrow(LogicException::class, "alike() needs its values to start the same, but swapping 'lamp1' and 'lamp2' changes the starting state: on: ['lamp1' => true] becomes ['lamp2' => true].");
});

it('refuses alike on a list that is not alone in its own call', function (Closure $chain, string $message) {
    expect($chain)->toThrow(LogicException::class, $message);
})->with([
    'a value that is not a string or an int' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['lamp1', 2.5])->alike(), 'alike() takes strings or ints, [float] is not one.'],
    'an object in the list' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['lamp1', new stdClass])->alike(), 'alike() takes strings or ints, [stdClass] is not one.'],
    'one value only' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['lamp1'])->alike(), 'alike() needs at least two different values.'],
    'the same value twice' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['lamp1', 'lamp1'])->alike(), 'alike() needs at least two different values.'],
    'no with()' => [fn () => expect(Room::class)->canReceive('switchOn')->alike(), 'alike() must come right after with() on a call, with one list of values.'],
    'a with() on the constructor' => [fn () => expect(Room::class)->with(lamps: 3)->alike(), 'alike() must come right after with() on a call, with one list of values.'],
    'a with() of two lists' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'], ['c', 'd'])->alike(), 'alike() must come right after with() on a call, with one list of values.'],
    'a list that overlaps another' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'])->alike()->canReceive('switchOff')->with(['b', 'c'])->alike(), 'alike() lists share the value [b] without being the same list.'],
]);

it('refuses alike next to a liveness rule, whichever comes first', function (Closure $chain, string $message) {
    expect($chain)->toThrow(LogicException::class, $message);
})->with([
    'alike() after toEventually()' => [fn () => expect(Room::class)->toEventually(fn () => true)->canReceive('switchOn')->with(['a', 'b'])->alike(), 'alike() is not supported with liveness rules yet.'],
    'toEventually() after alike()' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'])->alike()->toEventually(fn () => true), 'alike() is not supported with liveness rules yet, so toEventually() cannot follow it.'],
    'toAlwaysEventually() after alike()' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'])->alike()->toAlwaysEventually(fn () => true), 'so toAlwaysEventually() cannot follow it.'],
    'toEventuallyAlways() after alike()' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'])->alike()->toEventuallyAlways(fn () => true), 'so toEventuallyAlways() cannot follow it.'],
    'whenever()->toEventually() after alike()' => [fn () => expect(Room::class)->canReceive('switchOn')->with(['a', 'b'])->alike()->whenever(fn () => true)->toEventually(fn () => true), 'so toEventually() cannot follow it.'],
]);

it('refuses a list that is used only in part of an argument list', function () {
    expect(fn () => expect(Room::class)
        ->canReceive('switchOn')->with(['lamp1', 'lamp2', 'lamp3'])->alike()
        ->canReceive('switchOff')->with(['lamp1', 'lamp2'])
        ->toNever(fn () => false))->toThrow(LogicException::class, "alike() on 'lamp1', 'lamp2' and 'lamp3' needs every list that holds one of its values to hold all of them, but canReceive('switchOff') has only some.");
});

it('refuses a list that makes more than 720 permutations', function () {
    expect(fn () => expect(Room::class)
        ->canReceive('switchOn')->with(['a', 'b', 'c', 'd', 'e', 'f', 'g'])->alike()
        ->toNever(fn () => false))->toThrow(LogicException::class, 'alike() supports at most 720 permutations');
});

it('walks at random as it does without alike', function () {
    Settings::$random = true;
    Settings::$seed = 3;
    Settings::$walks = 50;

    expect(explorationFailure(fn () => room(4, alike: true)->toNever(fn (Room $room) => $room->lit() === 3)))->toContain('toNever broken')
        ->and(explorationFailure(fn () => room(4, alike: true, faulty: true)->toNever(fn (Room $room) => $room->lit() > 4)))->toBe('');
});
