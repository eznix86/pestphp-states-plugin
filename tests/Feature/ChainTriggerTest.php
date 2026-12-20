<?php

declare(strict_types=1);

use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Support;
use Pest\Expectation;

const SUITES = 'tests/Fixtures/Suites/';

it('fails the test when a chained rule is broken', function () {
    [$code, $output] = Support::pest([SUITES.'BrokenRule.php']);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNever broken, after 2 steps');
});

it('fails the test when only the last rule of a chain is broken', function () {
    [$code, $output] = Support::pest([SUITES.'StallAtTheEnd.php']);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('toNeverStall: stuck')->and($output)->toContain('coin() and push() all throw');
});

it('passes when no rule in the chain is broken', function () {
    [$code, $output] = Support::pest([SUITES.'PassingRules.php']);

    expect($code)->toBe(0)->and($output)->toContain('2 passed');
});

it('treats a chain without rules as an error and not as a pass', function () {
    [$code, $output] = Support::pest([SUITES.'NoRules.php']);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain('This exploration has no rules');
});

it('explores once for a chain of several rules', function () {
    $before = count(Stats::all());

    expect(Gate::class)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Gate $g) => false)
        ->toEndUp(fn (Gate $g) => true)
        ->toNeverStall();

    expect(count(Stats::all()) - $before)->toBe(1);
});

function gateChain(): Expectation
{
    return expect(Gate::class)->canReceive('coin')->canReceive('push')->mayThrow(NotAllowed::class);
}

function explorationsDuring(Closure $build): int
{
    $before = count(Stats::all());
    $build();

    return count(Stats::all()) - $before;
}

it('explores once when the whole chain is one statement', function () {
    expect(explorationsDuring(fn () => gateChain()->ignoring('x')->toNever(fn (Gate $g) => false)))->toBe(1);
});

it('explores once when the chain is built across statements', function () {
    $explorations = explorationsDuring(function () {
        $chain = gateChain();
        $chain->ignoring('x');
        $chain->toNever(fn (Gate $g) => false);
        $chain->toEndUp(fn (Gate $g) => true);
    });

    expect($explorations)->toBe(1);
});

it('explores once when the chain comes back from a helper that already holds a rule', function () {
    $explorations = explorationsDuring(function () {
        $chain = gateChain()->toNever(fn (Gate $g) => false);
        $chain->ignoring('x');
        $chain->toNeverStall();
    });

    expect($explorations)->toBe(1);
});

it('keeps a reused chain safe when ignoring() is called twice with the same field', function () {
    $explorations = explorationsDuring(function () {
        $chain = gateChain();
        $chain->ignoring('x');
        $chain->ignoring('x', 'y');
        $chain->toNever(fn (Gate $g) => false);
    });

    expect($explorations)->toBe(1);
});
