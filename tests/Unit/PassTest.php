<?php

declare(strict_types=1);

use Eznix86\PestStates\Pass;
use Eznix86\PestStates\State;
use Eznix86\PestStates\Store\Store;

it('reads the subject once however many rules ask', function () {
    $subject = new stdClass;
    $store = Mockery::mock(Store::class);
    $store->shouldReceive('current')->once()->andReturn($subject);
    $pass = new Pass($store);

    expect($pass->subject())->toBe($subject)->and($pass->subject())->toBe($subject);
});

it('remembers a subject that is gone', function () {
    $store = Mockery::mock(Store::class);
    $store->shouldReceive('current')->once()->andReturn(null);
    $pass = new Pass($store);

    expect($pass->subject())->toBeNull()->and($pass->subject())->toBeNull();
});

it('builds the state once however many rules ask', function () {
    $state = new State([], fn (): array => []);
    $store = Mockery::mock(Store::class);
    $store->shouldReceive('state')->once()->andReturn($state);
    $pass = new Pass($store);

    expect($pass->state())->toBe($state)->and($pass->state())->toBe($state);
});
