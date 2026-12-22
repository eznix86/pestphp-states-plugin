<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Scope;
use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Tests\Fixtures\Holder;
use Eznix86\PestStates\Tests\Fixtures\Registry;
use Illuminate\Container\Container;

function scoped(Container $app, array $instances = []): Scope
{
    return new Scope($app, $instances, new SharedState([]));
}

it('keeps what a request registers away from the other requests and from the container', function (string $register) {
    $app = new Container;
    $scope = scoped($app);

    $scope->enter(1);
    match ($register) {
        'bind' => $app->bind('flag', fn (): bool => true),
        'singleton' => $app->singleton('flag', fn (): bool => true),
        'instance' => $app->instance('flag', true),
        'alias' => $app->alias(stdClass::class, 'flag'),
    };
    $seenByOne = $app->bound('flag');
    $scope->enter(2);
    $seenByTwo = $app->bound('flag');
    $scope->enter(1);
    $seenByOneAgain = $app->bound('flag');
    $scope->leave();

    expect($seenByOne)->toBeTrue()->and($seenByTwo)->toBeFalse()->and($seenByOneAgain)->toBeTrue()->and($app->bound('flag'))->toBeFalse();
})->with(['bind', 'singleton', 'instance', 'alias']);

it('keeps what a request resolves away from the other requests', function () {
    $app = new Container;
    $app->singleton(stdClass::class);
    $scope = scoped($app);

    $scope->enter(1);
    $one = $app->make(stdClass::class);
    $scope->enter(2);
    $two = $app->make(stdClass::class);
    $scope->enter(1);

    expect($two)->not->toBe($one)->and($app->make(stdClass::class))->toBe($one);
});

it('starts every request with the given singletons and puts the container back when it leaves', function () {
    $app = new Container;
    $app->instance('before', 1);
    $given = ['given' => new stdClass];
    $scope = scoped($app, $given);

    $scope->enter(1);
    $inside = [$app->bound('given'), $app->bound('before')];
    $scope->leave();

    expect($inside)->toBe([true, false])->and($app->bound('before'))->toBeTrue()->and($app->bound('given'))->toBeFalse();
});

it('puts the container back when the work inside a request throws', function () {
    $app = new Container;
    $scope = scoped($app);

    expect(fn () => $scope->within(1, function () use ($app): never {
        $app->instance('flag', true);

        throw new RuntimeException('stop');
    }))->toThrow(RuntimeException::class, 'stop')
        ->and($app->bound('flag'))->toBeFalse();
});

it('returns what the work inside a request returns, and the request keeps what it registered', function () {
    $app = new Container;
    $scope = scoped($app);

    $returned = $scope->within(1, function () use ($app): string {
        $app->instance('flag', true);

        return 'done';
    });
    $scope->enter(1);

    expect($returned)->toBe('done')->and($app->bound('flag'))->toBeTrue();
});

it('reports the shared state it was given', function () {
    $scope = scoped(new Container);
    $before = $scope->shared();

    Registry::$count = 5;
    $after = $scope->shared();
    Registry::$count = 0;

    expect($after)->not->toBe($before)->and($scope->shared())->toBe($before);
});

it('gives every request its own nested objects of a given singleton that cannot be serialized', function () {
    $app = new Container;
    $scope = scoped($app, ['holder' => new Holder]);

    $scope->enter(1);
    $app->make('holder')->bump();
    $scope->enter(2);
    $two = $app->make('holder')->counter->count();
    $scope->leave();

    expect($two)->toBe(0);
});
