<?php

declare(strict_types=1);

use Eznix86\PestStates\Liveness\Action;
use Eznix86\PestStates\Liveness\Checker;
use Eznix86\PestStates\Liveness\Edge;
use Eznix86\PestStates\Liveness\Graph;
use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Liveness\Lasso;
use Eznix86\PestStates\Liveness\Observed;
use Eznix86\PestStates\Liveness\Paths;
use Eznix86\PestStates\Spec\Fairness;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;

/**
 * @param  array<int|string, string>  $states  state => '.' (nothing), 'p' (trigger), 'q' (answer) or 'b' (both)
 * @param  list<array{0: int|string, 1: int|string, 2: string}>  $edges
 * @param  list<int|string>  $starts
 */
function sketched(array $states, array $edges, array $starts): Graph
{
    $graph = new Graph;
    $out = [];

    foreach ($edges as [$from, $to, $action]) {
        $out[(string) $from][] = $action;
    }

    foreach ($states as $name => $holds) {
        $name = (string) $name;
        $actions = array_map(fn (string $action): Action => new Action($action, explode('(', $action)[0], $action), $out[$name] ?? []);
        $graph->add($name, [], new Observed($name, [0 => new Holds(str_contains('pb', $holds), str_contains('qb', $holds))], $actions));
    }

    $used = [];

    foreach ($edges as [$from, $to]) {
        $from = (string) $from;
        $option = $used[$from] ?? 0;
        $used[$from] = $option + 1;
        $graph->connect($from, $option, (string) $to, []);
    }

    foreach ($starts as $start) {
        $graph->begin((string) $start);
    }

    return $graph;
}

/**
 * @param  array<string, Fairness>  $fairness
 */
function searched(Graph $graph, RuleKind $kind, array $fairness = [], bool $leadsTo = false): ?Lasso
{
    $spec = new Spec('X');
    $spec->rules[] = new Rule($kind, fn () => true, $leadsTo ? fn () => true : null);
    $spec->fairness = $fairness;

    return (new Checker($graph, $spec))->counterexample();
}

/**
 * @param  list<Edge>  $edges
 */
function keys(array $edges): string
{
    return implode(',', array_map(fn (Edge $edge): string => $edge->action->key, $edges));
}

/**
 * @param  list<string>  $methods
 * @return array<string, Fairness>
 */
function weakly(array $methods): array
{
    return array_fill_keys($methods, Fairness::Weak);
}

it('keeps the first way into a state when two steps reach it at the same distance', function () {
    $graph = sketched(['a' => '.', 'm' => '.'], [['a', 'm', 'x'], ['a', 'm', 'y']], ['a']);

    $paths = Paths::from($graph, ['a' => 0], fn (): bool => true);

    expect(keys($paths->to('m')))->toBe('x');
});

it('improves a state that a source already gave a distance of two', function () {
    $graph = sketched(['a' => '.', 'm' => '.'], [['a', 'm', 'x']], ['a']);

    $paths = Paths::from($graph, ['a' => 0, 'm' => 2], fn (): bool => true);

    expect($paths->distance['m'])->toBe(1)->and(keys($paths->to('m')))->toBe('x');
});

it('goes on with the sources of a level after a source that a shorter way replaced', function () {
    $graph = sketched(['a' => '.', 'b' => '.', 'c' => '.', 'd' => '.'], [['a', 'b', 'x'], ['c', 'd', 'y']], ['a']);

    $paths = Paths::from($graph, ['a' => 0, 'b' => 5, 'c' => 5], fn (): bool => true);

    expect($paths->distance)->toEqual(['a' => 0, 'b' => 1, 'c' => 5, 'd' => 6]);
});

it('finds the loop that hides behind a state where the condition holds', function () {
    $graph = sketched(
        ['a' => '.', 'b' => '.', 'q' => 'q', 'c' => '.'],
        [['a', 'b', 'x'], ['b', 'a', 'y'], ['a', 'q', 'z'], ['b', 'q', 'z'], ['q', 'c', 'u'], ['c', 'c', 'w']],
        ['a'],
    );

    $lasso = searched($graph, RuleKind::AlwaysEventually, weakly(['x', 'y', 'z', 'w']));

    expect(keys($lasso?->prefix ?? []))->toBe('z,u')->and(keys($lasso?->cycle ?? []))->toBe('w');
});

it('takes the loop nearest to the start and not the one examined last', function () {
    $graph = sketched(
        ['a' => '.', 'b' => '.', 'c' => '.', 'd' => '.'],
        [['a', 'b', 'x'], ['a', 'd', 'y'], ['d', 'c', 'z'], ['b', 'b', 'u'], ['c', 'c', 'v']],
        ['a'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['x', 'y', 'z', 'u', 'v']));

    expect(keys($lasso?->prefix ?? []))->toBe('x')->and(keys($lasso?->cycle ?? []))->toBe('u');
});

it('takes the first loop when two loops are equally near', function () {
    $graph = sketched(
        ['a' => '.', 'b' => '.', 'c' => '.'],
        [['a', 'b', 'x'], ['a', 'c', 'y'], ['b', 'b', 'u'], ['c', 'c', 'v']],
        ['a'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['x', 'y', 'u', 'v']));

    expect(keys($lasso?->prefix ?? []))->toBe('x');
});

it('enters a loop at the state of its component that is listed first when several are equally near', function () {
    $graph = sketched(
        ['a' => '.', 'b' => '.', 'c' => '.'],
        [['a', 'b', 'x'], ['a', 'c', 'y'], ['b', 'c', 'u'], ['c', 'b', 'v']],
        ['a'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['x', 'y', 'u', 'v']));

    expect(keys($lasso?->prefix ?? []))->toBe('y')->and(keys($lasso?->cycle ?? []))->toBe('v,u');
});

it('walks to a step that is fair and inside the loop before a farther one', function () {
    $graph = sketched(
        ['s2' => '.', 'e' => '.', 's1' => '.'],
        [['e', 's1', 'p'], ['s1', 's2', 'y1'], ['s2', 'e', 'y2']],
        ['e'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['y1', 'y2']));

    expect(keys($lasso?->cycle ?? []))->toBe('p,y1,y2');
});

it('takes fair steps in the order they are declared when they are equally near', function () {
    $graph = sketched(['e' => '.', 's' => '.'], [['e', 's', 'p'], ['s', 'e', 'y1'], ['s', 'e', 'y2']], ['e']);

    $lasso = searched($graph, RuleKind::Eventually, weakly(['y1', 'y2']));

    expect(keys($lasso?->cycle ?? []))->toBe('p,y1,p,y2');
});

it('passes through a state where a weakly fair step is disabled, the one listed first when two are equally near', function () {
    $graph = sketched(
        ['e' => '.', 'u' => '.', 'v' => '.', 'z' => 'q'],
        [['e', 'u', 'x'], ['e', 'v', 'y'], ['u', 'e', 'r'], ['v', 'e', 's'], ['e', 'z', 'k']],
        ['e'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['k']));

    expect(keys($lasso?->cycle ?? []))->toBe('y,s');
});

it('needs the loop of an eventually-always counterexample to pass a state where the condition fails', function () {
    $graph = sketched(
        ['a' => 'q', 'b' => 'q', 'c' => '.'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['c', 'a', 'z']],
        ['a'],
    );

    $lasso = searched($graph, RuleKind::EventuallyAlways);

    expect(keys($lasso?->cycle ?? []))->toBe('x,y,z');
});

it('names a method once when two steps of one method could run in the stuck state', function () {
    $graph = sketched(['a' => '.', 'b' => '.'], [['a', 'b', 'x(1)'], ['a', 'b', 'x(2)'], ['a', 'b', 'y']], ['a']);

    $lasso = searched($graph, RuleKind::Eventually);

    expect($lasso?->advice)->toBe("Nothing forces the next step, so the system can stop here: add fairly('x', 'y') if the steps are guaranteed to happen.");
});

it('lists the hints in the order the loop visits its steps, starting from where it is entered', function () {
    $graph = sketched(
        ['e' => '.', 's' => '.', 'z' => 'q'],
        [['e', 's', 'p'], ['s', 'e', 'r'], ['e', 'z', 'm'], ['s', 'z', 'n']],
        ['e'],
    );

    $lasso = searched($graph, RuleKind::Eventually, weakly(['p', 'r']));

    expect($lasso?->advice)->toBe(
        "m is possible at some steps of this loop but never taken: declare stronglyFairly('m') if it is guaranteed to happen whenever it keeps being possible. "
        ."n is possible at some steps of this loop but never taken: declare stronglyFairly('n') if it is guaranteed to happen whenever it keeps being possible."
    );
});
