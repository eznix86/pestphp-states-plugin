<?php

declare(strict_types=1);

use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Support;
use Pest\Expectation;

it('fails the test when a chained rule is broken', function () {
    $message = explorationFailure(fn () => expect(Counter::class)
        ->canReceive('increment')
        ->toNever(fn (Counter $c) => $c->count() >= 2));

    expect($message)->toContain('toNever broken, after 2 steps');
});

it('fails the test when only the last rule of a chain is broken', function () {
    $message = explorationFailure(fn () => expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Gate $g) => false)
        ->toEndUp(fn (Gate $g) => true)
        ->toNeverStall());

    expect($message)->toContain('toNeverStall: stuck')->toContain('coin() and push() all throw');
});

it('passes when no rule in the chain is broken', function () {
    expect(explorationFailure(fn () => expect(Gate::class)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Gate $g) => false)
        ->toEndUp(fn (Gate $g) => true)
        ->toNeverStall()))->toBe('');
});

it('treats a chain without rules as an error and not as a pass', function () {
    [$code, $output] = Support::pest([Support::NO_RULES]);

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

it('keeps the exception of a test that fails before its chain is finished as the previous of the chain error', function () {
    $failing = function () {
        $chain = expect(Gate::class)->canReceive('coin');

        throw new RuntimeException('the original failure');
    };

    try {
        $failing();
    } catch (Throwable $thrown) {
    }

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($thrown->getMessage())->toContain('This exploration has no rules')
        ->and($thrown->getPrevious()?->getMessage())->toBe('the original failure');
});
