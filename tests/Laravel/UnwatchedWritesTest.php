<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Cashier;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Opener;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Payment;

const UNWATCHED_NOTE = 'Calls write to tables that are not part of the state: payments. Add watching(...) so rules see those changes.';

it('notes a table a plain class writes to when watching() does not list it', function () {
    expect(Cashier::class)
        ->canReceive('receive')->once()
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([UNWATCHED_NOTE]);
});

it('says nothing once watching() lists the table', function () {
    expect(Cashier::class)
        ->canReceive('receive')->once()
        ->watching(Payment::class)
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([]);
});

it('says nothing when watching() lists the table by name', function () {
    expect(Cashier::class)
        ->canReceive('receive')->once()
        ->watching('payments')
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([]);
});

it('says nothing when the call only reads the table', function () {
    expect(Cashier::class)
        ->canReceive('count')->once()
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([]);
});

it('says nothing when an Eloquent subject writes its own table', function () {
    expect(Order::factory()->pending())
        ->canReceive('cancel')->once()
        ->toNever(fn (Order $order) => false);

    expect(lastExploration()->notes)->toBe([]);
});

it('names a table written by concurrent requests once', function () {
    expect(Cashier::class)
        ->canReceive('receive')->concurrently(2)->once()
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([UNWATCHED_NOTE]);
});

it('fails a strict test on a table the state does not include', function () {
    $message = explorationFailure(fn () => expect(Cashier::class)
        ->canReceive('receive')->once()
        ->strict()
        ->toNever(fn (Cashier $cashier) => false));

    expect($message)->toContain(UNWATCHED_NOTE)->toContain('strict() fails the test on these notes');
});

it('notes a table once however many times it is written', function () {
    expect(Cashier::class)
        ->canReceive('receive')->atMost()->times(2)
        ->canReceive('count')->once()
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe([UNWATCHED_NOTE]);
});

it('lists every unwatched table, and leaves out the watched one', function () {
    expect(Cashier::class)
        ->canReceive('restock')->once()
        ->canReceive('receive')->once()
        ->watching(Payment::class)
        ->toNever(fn (Cashier $cashier) => false);

    expect(lastExploration()->notes)->toBe(['Calls write to tables that are not part of the state: products. Add watching(...) so rules see those changes.']);
});

it('says nothing about a write the subject makes when it is built', function () {
    expect(Opener::class)
        ->canReceive('look')->once()
        ->toNever(fn (Opener $opener) => false);

    expect(lastExploration()->notes)->toBe([]);
});
