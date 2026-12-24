<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\Parcel;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Docs\ParcelScenario;

it('never ships an unpaid parcel', function () {
    expect(ParcelScenario::class)
        ->canReceive('pay')
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->row(Parcel::class, 1)->shipped_at !== null && $state->row(Parcel::class, 1)->paid_at === null);
});

it('never ships an unpaid parcel within two steps', function () {
    expect(ParcelScenario::class)
        ->canReceive('pay')
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(2)
        ->toNever(fn (State $state) => $state->row(Parcel::class, 1)->shipped_at !== null && $state->row(Parcel::class, 1)->paid_at === null);
});

it('never ships a parcel that was not listed', function () {
    expect(ParcelScenario::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('ship')
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (State $state) => $state->row(Parcel::class, 1)->shipped_at !== null);
});
