<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

it('refuses a chain misuse with a message that says what to do', function (Closure $chain, string $message) {
    expect($chain)->toThrow(LogicException::class, $message);
})->with([
    'an empty list of values' => [fn () => expect(Gate::class)->canReceive('coin')->with([]), "with() after canReceive('coin') takes one non-empty array of values per argument."],
    'a value that is not a list' => [fn () => expect(Gate::class)->canReceive('coin')->with(5), "with() after canReceive('coin') takes one non-empty array of values per argument."],
    'mayReturn() without shouldReceive()' => [fn () => expect(Gate::class)->mayReturn(1), 'mayReturn() must come right after shouldReceive().'],
    'concurrently() without canReceive()' => [fn () => expect(Gate::class)->concurrently(2), 'concurrently() must come right after canReceive().'],
    'concurrently() with one request' => [fn () => expect(Gate::class)->canReceive('coin')->concurrently(1), 'concurrently() takes at least 2 requests.'],
    'concurrently() with nothing' => [fn () => expect(Gate::class)->canReceive('coin')->concurrently(), 'concurrently() needs a request count or with:.'],
    'concurrently() with a count and with:' => [fn () => expect(Gate::class)->canReceive('coin')->concurrently(3, with: 'cancel'), 'concurrently() takes a request count or with:, not both.'],
    'concurrently(with:) without canReceive()' => [fn () => expect(Gate::class)->concurrently(with: 'cancel'), 'concurrently() must come right after canReceive().'],
    'once() without canReceive()' => [fn () => expect(Gate::class)->once(), 'once(), twice() and times() must come right after canReceive().'],
    'a limit of zero' => [fn () => expect(Gate::class)->canReceive('coin')->times(0), 'A call limit must be at least 1.'],
    'atMost() without canReceive()' => [fn () => expect(Gate::class)->atMost(), 'atMost() must come right after canReceive().'],
    'atTimes() without a time' => [fn () => expect(Gate::class)->atTimes(), 'atTimes() needs at least one time.'],
    'mayThrow() with a class that is not an exception' => [fn () => expect(Gate::class)->mayThrow(Gate::class), 'mayThrow() takes exception classes, ['.Gate::class.'] is not one.'],
]);

it('reports a chain that is left unfinished once the test is over', function (Closure $chain, string $message) {
    expect(unfinishedChain($chain))->toContain($message);
})->with([
    'a chain with no calls' => [fn () => expect(Gate::class)->toNever(fn () => false), 'This exploration has no calls.'],
    'a whenever() with no toEndUp()' => [fn () => expect(Gate::class)->canReceive('coin')->mayThrow(NotAllowed::class)->toNever(fn () => false)->whenever(fn () => true), 'whenever() must be followed by toEndUp() or toEventually().'],
    'a chain with no rules' => [fn () => expect(Gate::class)->canReceive('coin'), 'This exploration has no rules.'],
]);
