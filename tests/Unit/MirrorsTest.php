<?php

declare(strict_types=1);

use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Symmetry\Meeting;
use Eznix86\PestStates\Symmetry\Mirrors;
use Eznix86\PestStates\Symmetry\State;
use Eznix86\PestStates\Symmetry\Symmetry;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

function counts(int $a, int $b): State
{
    return new State(['held' => [...array_fill(0, $a, 'a'), ...array_fill(0, $b, 'b')]], '');
}

function go(string $value): array
{
    return ['method' => 'go', 'arguments' => [$value]];
}

function boundary(array $taken, array $options, State $state, bool $cut = false): Outcome
{
    return new Outcome(Status::Boundary, $taken, [], [], $options, 'canonical', null, $cut, null, $state);
}

function child(array $taken, ?State $state, Status $status = Status::Boundary, array $defaults = []): Outcome
{
    return new Outcome($status, $taken, $defaults, [], [], '', null, false, null, $state);
}

function mirrors(array $outcomes, array $values = ['a', 'b'], int &$runs = 0): Mirrors
{
    $spec = new Spec(Wallet::class);
    $spec->alike = [$values];

    return new Mirrors(Symmetry::of($spec), function (array $prefix) use ($outcomes, &$runs): Outcome {
        $runs++;

        return $outcomes[implode(',', $prefix)] ?? throw new LogicException('Unexpected run '.implode(',', $prefix));
    });
}

function pair(array $outcomes, array $mirrorOptions = [], bool $cut = false): array
{
    $mirrors = mirrors([
        '0,0' => child([0, 0], counts(2, 0)),
        '0,1' => child([0, 1], counts(1, 1)),
        '1,0' => child([1, 0], new State(['held' => ['b', 'a']], '')),
        '1,1' => child([1, 1], counts(0, 2)),
        ...$outcomes,
    ]);
    $mirrors->represent(boundary([0], [go('a'), go('b')], counts(1, 0)));

    return [$mirrors, boundary([1], $mirrorOptions === [] ? [go('a'), go('b')] : $mirrorOptions, counts(0, 1), $cut)];
}

it('finds nothing wrong when the states after each call are mirrors', function () {
    [$mirrors, $mirror] = pair([]);

    expect($mirrors->meet($mirror)->verdict)->toBeNull();
});

it('checks a mirror state once, and a state that is not a mirror not at all', function () {
    [$mirrors, $mirror] = pair(['1,1' => child([1, 1], counts(9, 9))]);

    expect($mirrors->meet($mirror)->verdict)->toBeInstanceOf(Failure::class)
        ->and($mirrors->meet($mirror)->verdict)->toBeNull()
        ->and($mirrors->meet(boundary([0], [go('a'), go('b')], counts(1, 0)))->verdict)->toBeNull();
});

it('names the values and the calls when the states after a call are not mirrors', function () {
    [$mirrors, $mirror] = pair(['1,1' => child([1, 1], counts(1, 5))]);
    $verdict = $mirrors->meet($mirror)->verdict;

    expect($verdict?->kind)->toBe(FailureKind::NotAlike)
        ->and($verdict?->detail)->toBe("'a' and 'b' are not alike: after go('b') the state is not the mirror of the state after go('a'). They start from the states after no calls and no calls.");
});

it('says where the two states start from', function () {
    $mirrors = mirrors(['0,0' => child([0, 0], counts(2, 0)), '1,0' => child([1, 0], counts(9, 9))]);
    $mirrors->represent(new Outcome(Status::Boundary, [0], [], [new Step('start', ['a'])], [go('a')], 'canonical', null, false, null, counts(1, 0)));
    $mirror = new Outcome(Status::Boundary, [1], [], [new Step('start', ['b'])], [go('b')], 'canonical', null, false, null, counts(0, 1));

    expect($mirrors->meet($mirror)->verdict?->detail)->toContain("They start from the states after start('b') and start('a').");
});

it('fails when a call is missing from the mirror state', function () {
    [$mirrors, $mirror] = pair(['1,0' => child([1, 0], counts(0, 2))], [go('b')]);

    expect($mirrors->meet($mirror)->verdict?->detail)->toStartWith("'b' and 'a' are not alike: go('a') is allowed in one of the two mirror states and refused in the other.");
});

it('allows a call to be missing from a mirror state that the step limit cut short', function () {
    [$mirrors, $mirror] = pair(['1,0' => child([1, 0], counts(0, 2))], [go('b')], cut: true);

    expect($mirrors->meet($mirror)->verdict)->toBeNull();
});

it('fails when a mirror state allows a call that the state it mirrors does not', function () {
    [$mirrors, $mirror] = pair(['1,2' => child([1, 2], counts(0, 1))], [go('a'), go('b'), go('c')]);

    expect($mirrors->meet($mirror)->verdict?->detail)->toStartWith("'a' and 'b' are not alike: go('c') is allowed in one of the two mirror states and refused in the other.");
});

it('fails when a call is refused in one of the two states and not in the other', function () {
    [$mirrors, $mirror] = pair(['1,1' => child([1, 1], null, Status::Refused)]);

    expect($mirrors->meet($mirror)->verdict?->detail)->toStartWith("'a' and 'b' are not alike: go('b') is allowed in one of the two mirror states and refused in the other.");
});

it('accepts a call that is refused in both states', function () {
    [$mirrors, $mirror] = pair(['1,1' => child([1, 1], null, Status::Refused), '0,0' => child([0, 0], null, Status::Refused)]);

    expect($mirrors->meet($mirror)->verdict)->toBeNull();
});

it('compares every outcome a fake can give', function (array $mirrorOutcomes, bool $fails) {
    $alternatives = [['position' => 2, 'count' => 2, 'step' => 1]];
    [$mirrors, $mirror] = pair([
        '0,0' => child([0, 0, 0], counts(2, 0), defaults: $alternatives),
        '0,0,1' => child([0, 0, 1], counts(3, 0)),
        '1,1' => child([1, 1, 0], counts(0, 2), defaults: $alternatives),
        ...$mirrorOutcomes,
    ]);

    expect($mirrors->meet($mirror)->verdict instanceof Failure)->toBe($fails);
})->with([
    'the same outcomes' => [['1,1,1' => child([1, 1, 1], counts(0, 3))], false],
    'another state after the second outcome' => [['1,1,1' => child([1, 1, 1], counts(0, 4))], true],
    'an outcome the mirror lacks' => [['1,1' => child([1, 1, 0], counts(0, 2))], true],
    'another state after the first outcome' => [['1,1' => child([1, 1, 0], counts(9, 9), defaults: [['position' => 2, 'count' => 2, 'step' => 1]]), '1,1,1' => child([1, 1, 1], counts(0, 3))], true],
]);

it('hands back the paths that fail from a mirror state instead of comparing them', function () {
    $failed = new Outcome(Status::Failed, [1, 1], [], [], [], '', null, false, null, null);
    [$mirrors, $mirror] = pair(['1,1' => $failed]);
    $meeting = $mirrors->meet($mirror);

    expect($meeting->failing)->toBe([$failed])->and($meeting->verdict)->toBeNull();
});

it('compares the calls of a state with its own mirror images when the state is symmetric', function () {
    $mirrors = mirrors([
        '0,0' => child([0, 0], counts(1, 0)),
        '0,1' => child([0, 1], counts(0, 1)),
    ]);

    expect($mirrors->represent(boundary([0], [go('a'), go('b')], counts(0, 0)))->verdict)->toBeNull();

    $broken = mirrors([
        '0,0' => child([0, 0], counts(1, 0)),
        '0,1' => child([0, 1], counts(0, 2)),
    ]);

    expect($broken->represent(boundary([0], [go('a'), go('b')], counts(0, 0)))->verdict?->detail)
        ->toBe("'a' and 'b' are not alike: after go('b') the state is not the mirror of the state after go('a').");
});

it('leaves a symmetric state to the search when a call from it already fails', function () {
    $failed = new Outcome(Status::Failed, [0, 0], [], [], [], '', null, false, null, null);
    $mirrors = mirrors(['0,0' => $failed, '0,1' => child([0, 1], counts(0, 2))]);

    expect($mirrors->represent(boundary([0], [go('a'), go('b')], counts(0, 0))))->toEqual(new Meeting);
});

it('has nothing to compare for a state that no permutation leaves as it is', function () {
    $mirrors = mirrors([]);

    expect($mirrors->represent(boundary([0], [go('a'), go('b')], counts(1, 0)))->verdict)->toBeNull();
});

it('refuses a boundary with no form', function () {
    expect(fn () => mirrors([])->represent(new Outcome(Status::Boundary, [0], [], [], [], 'canonical')))
        ->toThrow(LogicException::class, 'A boundary state has no form.');
});

it('fails when the mirror state has an outcome that the state it mirrors lacks', function () {
    $alternatives = [['position' => 2, 'count' => 2, 'step' => 1]];
    [$mirrors, $mirror] = pair([
        '1,1' => child([1, 1, 0], counts(0, 2), defaults: $alternatives),
        '1,1,1' => child([1, 1, 1], counts(0, 3)),
    ]);

    expect($mirrors->meet($mirror)->verdict?->detail)->toStartWith("'a' and 'b' are not alike: after go('b') the state is not the mirror of the state after go('a').");
});

it('fails when the state it mirrors has an outcome that the mirror state lacks', function () {
    $mirrors = mirrors([
        '0,0' => child([0, 0, 0], counts(2, 0), defaults: [['position' => 2, 'count' => 2, 'step' => 1]]),
        '0,0,1' => child([0, 0, 1], counts(3, 0)),
        '1,0' => child([1, 0, 1], counts(0, 3)),
    ]);
    $mirrors->represent(boundary([0], [go('a')], counts(1, 0)));
    $verdict = $mirrors->meet(boundary([1], [go('b')], counts(0, 1)))->verdict;

    expect($verdict?->detail)->toStartWith("'a' and 'b' are not alike: after go('b') the state is not the mirror of the state after go('a').");
});

it('says it when the state it mirrors refuses a call that the mirror state allows', function () {
    [$mirrors, $mirror] = pair(['0,0' => child([0, 0], null, Status::Refused)]);

    expect($mirrors->meet($mirror)->verdict?->detail)->toStartWith("'a' and 'b' are not alike: go('b') is allowed in one of the two mirror states and refused in the other.");
});

it('tells two refusals apart from a refusal and a pruned path', function () {
    [$mirrors, $mirror] = pair(['0,0' => child([0, 0], null, Status::Refused), '1,1' => child([1, 1], null, Status::Pruned)]);

    expect($mirrors->meet($mirror)->verdict)->toBeInstanceOf(Failure::class);
});

it('names each value once when a call differs in several arguments', function () {
    $mirrors = mirrors(['0,0' => child([0, 0], counts(2, 0)), '1,0' => child([1, 0], counts(9, 9))]);
    $mirrors->represent(boundary([0], [['method' => 'go', 'arguments' => ['a', 'b']]], counts(1, 0)));
    $verdict = $mirrors->meet(boundary([1], [['method' => 'go', 'arguments' => ['b', 'a']]], counts(0, 1)))->verdict;

    expect($verdict?->detail)->toStartWith("'a' and 'b' are not alike: after go('b', 'a') the state is not the mirror of the state after go('a', 'b').");
});

it('keeps comparing after a call the step limit cut from the mirror state', function () {
    $mirrors = mirrors([
        '0,0' => child([0, 0], counts(2, 0)),
        '0,1' => child([0, 1], counts(1, 1)),
        '1,0' => child([1, 0], counts(9, 9)),
    ]);
    $mirrors->represent(boundary([0], [go('a'), go('b')], counts(1, 0)));

    expect($mirrors->meet(boundary([1], [go('a')], counts(0, 1), cut: true))->verdict?->detail)->toStartWith("'b' and 'a' are not alike: after go('a') the state is not the mirror of the state after go('b').");
});

it('compares a call with the first call of the mirror state that looks like it', function () {
    $mirrors = mirrors([
        '0,0' => child([0, 0], counts(2, 0)),
        '1,0' => child([1, 0], counts(0, 2)),
        '1,1' => child([1, 1], counts(9, 9)),
    ]);
    $mirrors->represent(boundary([0], [go('a')], counts(1, 0)));

    expect($mirrors->meet(boundary([1], [go('b'), go('b')], counts(0, 1)))->verdict?->detail)->toStartWith("'a' and 'b' are not alike: go('b') is allowed in one of the two mirror states and refused in the other.");
});

it('runs each call of a state once, however many permutations leave it as it is', function () {
    $runs = 0;
    $mirrors = mirrors([
        '0,0' => child([0, 0], new State(['held' => ['a']], '')),
        '0,1' => child([0, 1], new State(['held' => ['b']], '')),
        '0,2' => child([0, 2], new State(['held' => ['c']], '')),
    ], ['a', 'b', 'c'], $runs);

    expect($mirrors->represent(boundary([0], [go('a'), go('b'), go('c')], new State(['held' => []], '')))->verdict)->toBeNull()
        ->and($runs)->toBe(3);
});

it('checks every permutation that leaves a state as it is, not only the first', function () {
    $mirrors = mirrors([
        '0,0' => child([0, 0], new State(['held' => ['z']], '')),
        '0,1' => child([0, 1], new State(['held' => ['b']], '')),
        '0,2' => child([0, 2], new State(['held' => ['c']], '')),
    ], ['a', 'b', 'c']);

    expect($mirrors->represent(boundary([0], [go('a'), go('b'), go('c')], new State(['held' => []], '')))->verdict?->detail)
        ->toStartWith("'a' and 'b' are not alike: after go('b') the state is not the mirror of the state after go('a').");
});

it('does not allow a call that the permutation maps to a call the state lacks', function () {
    $mirrors = mirrors(['0,0' => child([0, 0], counts(1, 0))]);

    expect($mirrors->represent(boundary([0], [go('a')], counts(0, 0)))->verdict?->detail)
        ->toBe("'a' and 'b' are not alike: go('b') is allowed in one of the two mirror states and refused in the other.");
});
