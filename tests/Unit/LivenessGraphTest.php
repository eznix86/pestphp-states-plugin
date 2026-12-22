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
 * @param  array<string, string>  $states  state => which of the two conditions hold: p, q, b for both, . for none
 * @param  list<array{0: string, 1: string, 2: string}>  $edges  from, to, action
 * @param  list<string>  $starts
 */
function drawn(array $states, array $edges, array $starts = ['a']): Graph
{
    $graph = new Graph;
    $out = [];

    foreach ($edges as [$from, $to, $action]) {
        $out[$from][] = $action;
    }

    foreach ($states as $name => $holds) {
        $actions = array_map(fn (string $action): Action => new Action($action, explode('(', $action)[0], $action), $out[$name] ?? []);
        $graph->add($name, [], new Observed($name, [0 => new Holds(str_contains('pb', $holds), str_contains('qb', $holds))], $actions));
    }

    $used = [];

    foreach ($edges as [$from, $to, $action]) {
        $option = $used[$from] ?? 0;
        $used[$from] = $option + 1;
        $graph->connect($from, $option, $to, []);
    }

    foreach ($starts as $start) {
        $graph->begin($start);
    }

    return $graph;
}

/**
 * @param  array<string, Fairness>  $fairness
 */
function counterexample(Graph $graph, RuleKind $kind, array $fairness = [], bool $leadsTo = false): ?Lasso
{
    $spec = new Spec('X');
    $spec->rules[] = new Rule($kind, fn () => true, $leadsTo ? fn () => true : null);
    $spec->fairness = $fairness;

    return (new Checker($graph, $spec))->counterexample();
}

/**
 * @param  list<Edge>  $edges
 */
function actions(array $edges): string
{
    return implode(',', array_map(fn (Edge $edge): string => $edge->action->key, $edges));
}

it('finds the distance of every state from several sources and stops at forbidden states', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => '.', 'd' => '.', 'e' => '.'], [['a', 'b', 'x'], ['b', 'c', 'y'], ['c', 'd', 'z'], ['e', 'c', 'w']]);

    $everywhere = Paths::from($graph, ['a' => 0], fn (): bool => true);
    $skipping = Paths::from($graph, ['a' => 0], fn (string $state): bool => $state !== 'c');
    $later = Paths::from($graph, ['a' => 5, 'e' => 0], fn (): bool => true);

    expect($everywhere->distance)->toEqual(['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3])
        ->and(actions($everywhere->to('d')))->toBe('x,y,z')
        ->and($everywhere->to('a'))->toBe([])
        ->and($everywhere->root('d'))->toBe('a')
        ->and($skipping->distance)->toEqual(['a' => 0, 'b' => 1])
        ->and($later->distance)->toEqual(['a' => 5, 'e' => 0, 'b' => 6, 'c' => 1, 'd' => 2])
        ->and($later->root('d'))->toBe('e')
        ->and(actions($later->to('d')))->toBe('w,z');
});

it('keeps the shorter way into a state that two sources both reach', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => '.'], [['a', 'b', 'x'], ['b', 'c', 'y']]);

    $paths = Paths::from($graph, ['a' => 0, 'b' => 9], fn (): bool => true);

    expect($paths->distance)->toEqual(['a' => 0, 'b' => 1, 'c' => 2])->and($paths->root('c'))->toBe('a');
});

it('joins one edge per source, target and action, and keeps edges whose target is not known', function () {
    $graph = new Graph;
    $one = new Action('one', 'one', 'one');
    $graph->add('a', [], new Observed('a', [0 => new Holds(false, false)], [$one, $one]));
    $graph->begin('a');
    $graph->begin('ghost');
    $graph->connect('a', 0, 'a', [1]);
    $graph->connect('a', 1, 'a', [2]);
    $graph->connect('a', 0, 'ghost', [3]);

    expect($graph->starts())->toBe(['a'])
        ->and($graph->ids())->toBe(['a'])
        ->and($graph->has('ghost'))->toBeFalse()
        ->and($graph->has('a'))->toBeTrue()
        ->and(count($graph->successors('a')))->toBe(1)
        ->and(count($graph->edges()))->toBe(2)
        ->and(count($graph->enabled('a')))->toBe(2);
});

it('keeps the first observation of a state', function () {
    $graph = new Graph;
    $graph->add('a', [1], new Observed('a', [0 => new Holds(false, true)], []));
    $graph->add('b', [2], new Observed('a', [0 => new Holds(false, false)], []));

    expect($graph->holds('a', 0)->check)->toBeTrue()->and($graph->ids())->toBe(['a']);
});

it('cuts the choices of an edge at the choices that lead to its source', function () {
    $graph = new Graph;
    $graph->add('root', [4, 5], new Observed('s', [0 => new Holds(false, false)], [new Action('k', 'm', 'm()')]));
    $graph->connect('root', 0, 't', [4, 5, 0, 7]);

    expect($graph->edges()[0]->tail)->toBe([0, 7]);
});

it('stops the system in the first state when nothing is fair', function () {
    $graph = drawn(['a' => '.', 'b' => '.'], [['a', 'b', 'x'], ['b', 'a', 'y']]);

    $lasso = counterexample($graph, RuleKind::Eventually);

    expect(actions($lasso->prefix ?? []))->toBe('')
        ->and($lasso?->cycle)->toBe([])
        ->and($lasso?->advice)->toContain("add fairly('x') if the steps are guaranteed to happen");
});

it('finds no counterexample when the condition holds in the first state', function () {
    $graph = drawn(['a' => 'q', 'b' => '.'], [['a', 'b', 'x'], ['b', 'a', 'y']]);

    expect(counterexample($graph, RuleKind::Eventually))->toBeNull();
});

it('says nothing can make the condition true in a state without steps', function () {
    $graph = drawn(['a' => '.'], []);

    expect(counterexample($graph, RuleKind::Eventually)?->advice)->toBe('No call can run in this state, so nothing can make the condition true.');
});

it('puts every weakly fair step that has an edge in the loop into the cycle', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y'], ['b', 'c', 'z']]);

    $lasso = counterexample($graph, RuleKind::Eventually, ['x' => Fairness::Weak, 'y' => Fairness::Weak]);

    expect(actions($lasso?->prefix ?? []))->toBe('')->and(actions($lasso?->cycle ?? []))->toBe('x,y');
});

it('drops a loop where a weakly fair step is enabled everywhere and never taken', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y'], ['a', 'c', 'z'], ['b', 'c', 'z']]);

    expect(counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Weak]))->toBeNull();
});

it('keeps a loop where a weakly fair step is enabled in only some states', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y'], ['a', 'c', 'z']]);

    $lasso = counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Weak]);

    expect(actions($lasso?->cycle ?? []))->toBe('x,y');
});

it('visits a state where a weakly fair step is disabled', function () {
    $graph = drawn(
        ['a' => '.', 'b' => '.', 'c' => '.', 'd' => 'q'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['c', 'a', 'w'], ['a', 'd', 'z'], ['b', 'd', 'z']],
    );

    $lasso = counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Weak]);

    expect(array_map(fn (Edge $edge): string => $edge->to, $lasso?->cycle ?? []))->toContain('c');
});

it('drops the states where a strongly fair step is enabled and looks for a loop in what is left', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y'], ['a', 'c', 'z']]);

    $lasso = counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Strong]);

    expect(actions($lasso?->prefix ?? []))->toBe('x')->and($lasso?->cycle)->toBe([]);
    expect(counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Strong, 'y' => Fairness::Weak]))->toBeNull();
});

it('lets a strongly fair step be taken inside the loop', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'z'], ['b', 'a', 'y'], ['a', 'c', 'z']]);

    $lasso = counterexample($graph, RuleKind::Eventually, ['z' => Fairness::Strong, 'y' => Fairness::Weak]);

    expect(actions($lasso?->cycle ?? []))->toBe('z,y');
});

it('walks to the loop that is closest to the first state', function () {
    $graph = drawn(
        ['a' => '.', 'b' => '.', 'c' => '.', 'd' => '.', 'e' => '.'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['c', 'd', 'u'], ['d', 'c', 'v'], ['a', 'e', 'p'], ['e', 'e', 'q']],
    );

    $lasso = counterexample($graph, RuleKind::Eventually, array_fill_keys(['x', 'y', 'u', 'v', 'p', 'q'], Fairness::Weak));

    expect(actions($lasso?->prefix ?? []))->toBe('p')->and(actions($lasso?->cycle ?? []))->toBe('q');
});

it('takes the way in through states where the condition is false only', function () {
    $graph = drawn(
        ['a' => '.', 'b' => 'q', 'c' => '.', 'd' => '.'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['a', 'd', 'w'], ['d', 'c', 'v'], ['c', 'c', 'q']],
    );

    $lasso = counterexample($graph, RuleKind::Eventually, array_fill_keys(['x', 'y', 'w', 'v', 'q'], Fairness::Weak));

    expect(actions($lasso?->prefix ?? []))->toBe('w,v');
});

it('lets an always-eventually counterexample come in through states where the condition holds', function () {
    $graph = drawn(
        ['a' => '.', 'b' => 'q', 'c' => '.'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['c', 'c', 'q']],
    );

    $lasso = counterexample($graph, RuleKind::AlwaysEventually, array_fill_keys(['x', 'y', 'q'], Fairness::Weak));

    expect(actions($lasso?->prefix ?? []))->toBe('x,y')->and(actions($lasso?->cycle ?? []))->toBe('q');
});

it('needs a state where the condition fails on an eventually-always loop', function () {
    $graph = drawn(
        ['a' => 'q', 'b' => 'q', 'c' => '.'],
        [['a', 'b', 'x'], ['b', 'a', 'y'], ['b', 'c', 'z'], ['c', 'b', 'w']],
    );

    $lasso = counterexample($graph, RuleKind::EventuallyAlways, ['x' => Fairness::Weak, 'y' => Fairness::Weak, 'z' => Fairness::Weak, 'w' => Fairness::Weak]);

    expect(array_map(fn (Edge $edge): string => $edge->to, $lasso?->cycle ?? []))->toContain('c');
});

it('finds no eventually-always counterexample when the condition holds in every loop', function () {
    $graph = drawn(['a' => 'q', 'b' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y']]);

    expect(counterexample($graph, RuleKind::EventuallyAlways, ['x' => Fairness::Weak, 'y' => Fairness::Weak]))->toBeNull();
});

it('starts a leads-to search at the nearest state where the trigger holds and the answer does not', function () {
    $graph = drawn(
        ['a' => '.', 'b' => 'q', 'c' => 'p', 'd' => 'p', 'e' => '.'],
        [['a', 'b', 'x'], ['b', 'c', 'y'], ['a', 'd', 'w'], ['c', 'e', 'u'], ['d', 'e', 'v'], ['e', 'e', 'q']],
    );

    $lasso = counterexample($graph, RuleKind::Eventually, array_fill_keys(['x', 'y', 'w', 'u', 'v', 'q'], Fairness::Weak), leadsTo: true);

    expect(actions($lasso?->prefix ?? []))->toBe('w,v')->and(actions($lasso?->cycle ?? []))->toBe('q');
});

it('leaves a leads-to rule alone when the answer comes in every path from the trigger', function () {
    $graph = drawn(['a' => 'p', 'b' => 'q'], [['a', 'b', 'x'], ['b', 'b', 'y']]);

    expect(counterexample($graph, RuleKind::Eventually, ['x' => Fairness::Weak, 'y' => Fairness::Weak], leadsTo: true))->toBeNull();
});

it('says nothing is wrong when the trigger of a leads-to rule is never reached with the answer missing', function () {
    $graph = drawn(['a' => '.'], [['a', 'a', 'x']]);

    expect(counterexample($graph, RuleKind::Eventually, [], leadsTo: true))->toBeNull();
});

it('suggests strong fairness for a step that is possible only at some states of the loop', function () {
    $graph = drawn(['a' => '.', 'b' => '.', 'c' => 'q'], [['a', 'b', 'x'], ['b', 'a', 'y'], ['a', 'c', 'z(0)']]);

    $lasso = counterexample($graph, RuleKind::Eventually, ['x' => Fairness::Weak, 'y' => Fairness::Weak]);

    expect($lasso?->advice)->toBe("z(0) is possible at some steps of this loop but never taken: declare stronglyFairly('z') if it is guaranteed to happen whenever it keeps being possible.");
});

it('gives no advice when every step that could happen is taken or already strongly fair', function () {
    $graph = drawn(['a' => '.', 'b' => '.'], [['a', 'b', 'x'], ['b', 'a', 'y']]);

    expect(counterexample($graph, RuleKind::Eventually, ['x' => Fairness::Weak, 'y' => Fairness::Weak])?->advice)->toBeNull();
});

it('keeps its place in a large loop and does not overflow the stack', function () {
    $states = [];
    $edges = [];

    foreach (range(0, 3000) as $index) {
        $states['s'.$index] = '.';
        $edges[] = ['s'.$index, 's'.(($index + 1) % 3001), 'x'.$index];
    }

    $graph = drawn($states, $edges, ['s0']);

    $lasso = counterexample($graph, RuleKind::Eventually, array_fill_keys(['x0'], Fairness::Weak));

    expect(count($lasso?->cycle ?? []))->toBe(3001);
});
