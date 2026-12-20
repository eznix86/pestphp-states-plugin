<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Biller;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Tally;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

it('stubs the helper of a subject built from the container, with the bound fake injected', function () {
    $message = explorationFailure(fn () => expect(Biller::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->shouldReceive('fetchRate')->mayReturn(1.0, 1.5)
        ->canReceive('bill')->once()
        ->toNever(fn (Biller $biller) => $biller->charged() === 150 && $biller->result() === 'declined'));

    expect($message)
        ->toContain('Biller::fetchRate → 1.5')
        ->toContain("PaymentGateway::charge → 'declined'")
        ->toContain('toNever broken, after 1 step');
});

it('does not carry a singleton from one replay into the next', function () {
    app()->singleton(Tally::class);

    expect(Biller::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('bill')->once()
        ->toNever(fn (Biller $biller) => app(Tally::class)->count() > 1);
});
