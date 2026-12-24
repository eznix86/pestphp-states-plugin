<?php

declare(strict_types=1);

use Eznix86\PestStates\Result\FakeCall;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

function callReturning(mixed $outcome): FakeCall
{
    return new FakeCall(PaymentGateway::class, 'charge', [], $outcome, __FILE__, 1);
}

it('keys a thrown outcome by its exception class', function () {
    expect(callReturning(new NotAllowed)->outcomeKey())->toBe(NotAllowed::class)
        ->and(callReturning(new NotAllowed('other message'))->outcomeKey())->toBe(NotAllowed::class);
});

it('gives the same key to equal outcomes and another key to different ones', function () {
    expect(callReturning('ok')->outcomeKey())->toBe(callReturning('ok')->outcomeKey())
        ->and(callReturning('ok')->outcomeKey())->not->toBe(callReturning('declined')->outcomeKey())
        ->and(callReturning(['a' => 1])->outcomeKey())->not->toBe(callReturning(['a' => 2])->outcomeKey())
        ->and(callReturning(null)->outcomeKey())->not->toBe(callReturning(false)->outcomeKey());
});
