<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Reservation;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Room;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Ticket;
use Illuminate\Database\QueryException;

function chargeAgainstCancelWithChildRows(bool $real = false): void
{
    $chain = expect(Reservation::class)
        ->watching(Room::class, Ticket::class)
        ->canReceive('charge')->concurrently(with: 'cancel')
        ->canReceive('cancel')
        ->mayThrow(QueryException::class);

    ($real ? $chain->onConnection('testing') : $chain)
        ->toNever(fn (Reservation $r) => $r->tickets() === 0);
}

it('keeps the child rows of a parent row another request wrote in a transaction', function () {
    chargeAgainstCancelWithChildRows();
});

it('keeps the child rows of a parent row another request wrote in a transaction on the real database', function () {
    onRealDatabase();

    chargeAgainstCancelWithChildRows(real: true);
});
