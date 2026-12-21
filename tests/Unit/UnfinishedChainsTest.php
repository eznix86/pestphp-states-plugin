<?php

declare(strict_types=1);

use Eznix86\PestStates\UnfinishedChains;

afterEach(function () {
    UnfinishedChains::discard();
});

it('keeps the first error it was given', function () {
    UnfinishedChains::report(new LogicException('first'));
    UnfinishedChains::report(new LogicException('second'));

    expect(UnfinishedChains::take()?->getMessage())->toBe('first')->and(UnfinishedChains::take())->toBeNull();
});

it('runs a deferred exploration once, when asked', function () {
    $ran = 0;
    UnfinishedChains::defer(function () use (&$ran) {
        $ran++;
    });

    expect($ran)->toBe(0);

    UnfinishedChains::explore();
    UnfinishedChains::explore();

    expect($ran)->toBe(1);
});

it('drops what was deferred and reported when it is told to discard', function () {
    $ran = false;
    UnfinishedChains::defer(function () use (&$ran) {
        $ran = true;
    });
    UnfinishedChains::report(new LogicException('open'));

    UnfinishedChains::discard();
    UnfinishedChains::explore();

    expect($ran)->toBeFalse()->and(UnfinishedChains::take())->toBeNull();
});
