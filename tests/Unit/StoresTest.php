<?php

declare(strict_types=1);

use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\ObjectStore;
use Eznix86\PestStates\Stores;
use Eznix86\PestStates\Tests\Fixtures\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

function needing(Spec $spec, array $watching = [], bool $mayCrash = false, ?string $connection = null): Spec
{
    $spec->watching = $watching;
    $spec->mayCrash = $mayCrash;
    $spec->connection = $connection;

    return $spec;
}

function walletSpec(): Spec
{
    $spec = new Spec(Wallet::class);
    $spec->calls = [new CallSpec('deposit')];

    return $spec;
}

it('keeps a plain object in memory when nothing needs a database', function () {
    expect(Stores::for(walletSpec()))->toBeInstanceOf(ObjectStore::class);
});

it('asks for a booted Laravel app when the exploration needs a database', function (Spec $spec) {
    expect(fn () => Stores::for($spec))->toThrow(LogicException::class, 'need a booted Laravel app');
})->with([
    'watching' => fn () => needing(walletSpec(), watching: ['orders']),
    'mayCrash' => fn () => needing(walletSpec(), mayCrash: true),
    'onConnection' => fn () => needing(walletSpec(), connection: 'mysql'),
    'a factory' => fn () => new Spec(Mockery::mock(Factory::class)),
    'concurrently' => function () {
        $spec = walletSpec();
        $spec->calls[0]->concurrent = 2;

        return $spec;
    },
]);

it('asks for a booted Laravel app for the queue', function () {
    $spec = walletSpec();
    $spec->queue = true;

    expect(fn () => Stores::for($spec))->toThrow(LogicException::class, 'withQueue() needs a booted Laravel app');
});

it('does not ask for Laravel for a call that runs one request', function () {
    $spec = walletSpec();
    $spec->calls[0]->concurrent = 1;

    expect(Stores::for($spec))->toBeInstanceOf(ObjectStore::class);
});
