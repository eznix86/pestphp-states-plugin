<?php

declare(strict_types=1);

use Eznix86\PestStates\Liveness\Action;
use Eznix86\PestStates\Liveness\Graph;
use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Liveness\Observed;

/**
 * @param  list<string>  $actionKeys
 */
function graphWith(string $state, array $actionKeys): Graph
{
    $graph = new Graph;
    $graph->add($state, [], new Observed($state, [0 => new Holds(false, false)], array_map(fn (string $key): Action => new Action($key, $key, $key), $actionKeys)));

    return $graph;
}

it('lists the starts that are known, as a list, when an unknown start comes first', function () {
    $graph = graphWith('a', []);
    $graph->begin('ghost');
    $graph->begin('a');

    expect($graph->starts())->toBe(['a']);
});

it('lists the steps that lead to a known state, as a list, when a step to an unknown state comes first', function () {
    $graph = graphWith('a', ['x', 'y']);
    $graph->connect('a', 0, 'ghost', []);
    $graph->connect('a', 1, 'a', []);

    expect(array_is_list($graph->successors('a')))->toBeTrue()
        ->and(count($graph->successors('a')))->toBe(1);
});

it('lists the steps enabled in a state as a list', function () {
    $graph = graphWith('a', ['x', 'y']);
    $graph->connect('a', 0, 'a', []);
    $graph->connect('a', 1, 'a', []);

    expect(array_is_list($graph->enabled('a')))->toBeTrue()
        ->and(count($graph->enabled('a')))->toBe(2);
});

it('keeps the first record of a step that is connected twice', function () {
    $graph = graphWith('a', ['x']);
    $graph->connect('a', 0, 'a', [1]);
    $graph->connect('a', 0, 'a', [2]);

    expect(count($graph->edges()))->toBe(1)->and($graph->edges()[0]->tail)->toBe([1]);
});

it('keeps apart the steps whose target and action names run together', function () {
    $graph = new Graph;
    $graph->add('s', [], new Observed('s', [0 => new Holds(false, false)], [new Action('bc', 'bc', 'bc'), new Action('c', 'c', 'c'), new Action('ca', 'ca', 'ca')]));

    foreach (['a', 'ab', 'b'] as $target) {
        $graph->add($target, [], new Observed($target, [0 => new Holds(false, false)], []));
    }

    $graph->connect('s', 0, 'a', []);
    $graph->connect('s', 1, 'ab', []);
    $graph->connect('s', 2, 'b', []);

    expect(count($graph->edges()))->toBe(3);
});

it('keeps apart two actions to the same state', function () {
    $graph = graphWith('a', ['x', 'y']);
    $graph->connect('a', 0, 'a', []);
    $graph->connect('a', 1, 'a', []);

    expect(count($graph->edges()))->toBe(2);
});
