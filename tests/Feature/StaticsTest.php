<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Entrance;

it('starts every path with the statics of your code as they were before the exploration', function () {
    expect(Entrance::class)
        ->canReceive('enter')->with([1, 2])->once()
        ->toNever(fn () => Entrance::$entered > 2 || count(Entrance::$log) > 1);
});

it('puts the statics of your code back once the exploration is over', function () {
    expect(Entrance::class)
        ->canReceive('enter')->with([1, 2])->once()
        ->toNever(fn () => false);

    expect(Entrance::$entered)->toBe(0)->and(Entrance::$log)->toBe([]);
});

it('tells apart two states that differ only in a static of your code', function () {
    $message = explorationFailure(fn () => expect(Entrance::class)
        ->canReceive('enter')->with([1])
        ->toNever(fn () => Entrance::$entered >= 3));

    expect($message)->toContain('toNever broken, after 3 steps');
});
