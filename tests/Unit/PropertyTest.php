<?php

declare(strict_types=1);

use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Liveness\Property;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;

function lassoStates(string $pattern): array
{
    return array_map(fn (string $symbol): Holds => new Holds(str_contains('pb', $symbol), str_contains('qb', $symbol)), str_split($pattern));
}

function property(RuleKind $kind, bool $leadsTo = false): Property
{
    return new Property(0, new Rule($kind, fn () => true, $leadsTo ? fn () => true : null));
}

it('says whether a loop breaks a rule from the states of the lasso', function (RuleKind $kind, bool $leadsTo, string $states, int $loop, bool $violated) {
    expect(property($kind, $leadsTo)->violatedBy(lassoStates($states), $loop))->toBe($violated);
})->with([
    'eventually, q never holds' => [RuleKind::Eventually, false, '...', 1, true],
    'eventually, q holds in the prefix' => [RuleKind::Eventually, false, '.q..', 2, false],
    'eventually, q holds in the loop' => [RuleKind::Eventually, false, '..q.', 1, false],
    'eventually, q holds at the first state' => [RuleKind::Eventually, false, 'q', 0, false],
    'eventually, a stutter in a state without q' => [RuleKind::Eventually, false, '..', 1, true],
    'always eventually, q is missing from the loop' => [RuleKind::AlwaysEventually, false, 'q...', 1, true],
    'always eventually, q comes back in the loop' => [RuleKind::AlwaysEventually, false, '.q..', 1, false],
    'always eventually, q holds only in the prefix' => [RuleKind::AlwaysEventually, false, 'q.', 1, true],
    'always eventually, a stutter in a state with q' => [RuleKind::AlwaysEventually, false, '.q', 1, false],
    'eventually always, q drops in the loop' => [RuleKind::EventuallyAlways, false, 'qq.q', 1, true],
    'eventually always, q holds in the whole loop' => [RuleKind::EventuallyAlways, false, '.qqq', 1, false],
    'eventually always, a stutter in a state without q' => [RuleKind::EventuallyAlways, false, 'q.', 1, true],
    'leads to, p is never followed by q' => [RuleKind::Eventually, true, '.p...', 2, true],
    'leads to, q follows p in the prefix' => [RuleKind::Eventually, true, 'pq...', 2, false],
    'leads to, p comes only after the last q of the prefix' => [RuleKind::Eventually, true, 'q.p..', 3, true],
    'leads to, p holds in the loop and q does not' => [RuleKind::Eventually, true, '..p.', 1, true],
    'leads to, p holds together with q' => [RuleKind::Eventually, true, 'b...', 1, false],
    'leads to, p never holds' => [RuleKind::Eventually, true, '....', 1, false],
    'leads to, q holds in the loop' => [RuleKind::Eventually, true, 'p.q.', 2, false],
    'leads to, p holds before a q that comes back' => [RuleKind::Eventually, true, 'pq.p..', 3, true],
    'leads to, an earlier p is answered and a later p is not' => [RuleKind::Eventually, true, 'pqp..', 3, true],
]);

it('lets a state stay on a loop only when the rule allows it', function (RuleKind $kind, bool $check, bool $allowed) {
    expect(property($kind)->allows(new Holds(false, $check)))->toBe($allowed);
})->with([
    [RuleKind::Eventually, true, false],
    [RuleKind::Eventually, false, true],
    [RuleKind::AlwaysEventually, true, false],
    [RuleKind::AlwaysEventually, false, true],
    [RuleKind::EventuallyAlways, true, true],
    [RuleKind::EventuallyAlways, false, true],
]);

it('asks only eventually-always for a state where the condition fails', function (RuleKind $kind, bool $demands) {
    expect(property($kind)->demands())->toBe($demands);
})->with([
    [RuleKind::Eventually, false],
    [RuleKind::AlwaysEventually, false],
    [RuleKind::EventuallyAlways, true],
]);

it('constrains the way in only for eventually', function (RuleKind $kind, bool $constrains) {
    expect(property($kind)->constrainsPrefix())->toBe($constrains);
})->with([
    [RuleKind::Eventually, true],
    [RuleKind::AlwaysEventually, false],
    [RuleKind::EventuallyAlways, false],
]);

it('starts a search at the first state, or at any state where the trigger holds', function (bool $leadsTo, bool $when, bool $check, bool $initial, bool $starts) {
    expect(property(RuleKind::Eventually, $leadsTo)->starts(new Holds($when, $check), $initial))->toBe($starts);
})->with([
    'plain, first state' => [false, false, false, true, true],
    'plain, later state' => [false, false, false, false, false],
    'plain, first state with q' => [false, false, true, true, false],
    'leads to, trigger holds' => [true, true, false, false, true],
    'leads to, no trigger' => [true, false, false, true, false],
    'leads to, trigger with q' => [true, true, true, false, false],
]);

it('breaks on a state where the condition is false', function () {
    expect(property(RuleKind::Eventually)->breaks(new Holds(false, false)))->toBeTrue()
        ->and(property(RuleKind::Eventually)->breaks(new Holds(false, true)))->toBeFalse()
        ->and(property(RuleKind::AlwaysEventually)->kind())->toBe(RuleKind::AlwaysEventually);
});
