<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Vending\Dispenser;
use Eznix86\PestStates\Tests\Fixtures\Vending\VendingMachine;

function vendingMachine(bool $keepsBalanceAfterJam = false): Closure
{
    return fn () => expect(VendingMachine::class)
        ->with(keepsBalanceAfterJam: $keepsBalanceAfterJam)
        ->fake(Dispenser::class, fn ($fake) => $fake->shouldReceive('dispense')->mayReturn('ok', 'jammed'))
        ->canReceive('insert')->with([1, 2])->atMost()->times(2)
        ->canReceive('select')->with(['cola'])
        ->canReceive('refund')
        ->mayThrow(NotAllowed::class)
        ->maxSteps(4);
}

it('finds a jam that breaks the conservation rule in two steps', function () {
    $message = explorationFailure(fn () => vendingMachine(keepsBalanceAfterJam: true)()
        ->toNever(fn (VendingMachine $machine) => ! $machine->isBalanced()));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  insert(2)')
        ->toContain(<<<'TRACE'
            2  select('cola')  Dispenser::dispense → 'jammed'
            TRACE)
        ->toContain('Rule broken: toNever(');
});

it('finds a jam that refunds the coin and still lets the same coin buy a drink', function () {
    $message = explorationFailure(fn () => vendingMachine(keepsBalanceAfterJam: true)()
        ->toNever(fn (VendingMachine $machine) => $machine->paidOut() > $machine->moneyIn()));

    expect($message)
        ->toContain('after 3 steps')
        ->toContain("2  select('cola')  Dispenser::dispense → 'jammed'")
        ->toContain("3  select('cola')  Dispenser::dispense → 'ok'");
});

it('keeps money in equal to sales, refunds and balance on every path of the fixed machine', function () {
    vendingMachine()()->toNever(fn (VendingMachine $machine) => ! $machine->isBalanced());
});

it('passes not->toNever for the double payout of the buggy machine and fails it on the fixed machine', function () {
    $paidTwice = fn (VendingMachine $machine) => $machine->paidOut() > $machine->moneyIn();

    vendingMachine(keepsBalanceAfterJam: true)()->not->toNever($paidTwice);

    expect(explorationFailure(fn () => vendingMachine()()->not->toNever($paidTwice)))->toContain('not->toNever found no bug');
});
