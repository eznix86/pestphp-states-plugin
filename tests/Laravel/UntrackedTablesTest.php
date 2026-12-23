<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Laravel\Journal;

it('refuses a table it cannot track and names the table', function (string $method, string $table, string $reason) {
    $message = explorationFailure(fn () => expect(Journal::class)
        ->canReceive($method)->concurrently(2)->once()
        ->toNever(fn () => false));

    expect($message)->toContain('['.$table.']')->toContain($reason)->toContain('onConnection()');
})->with([
    'no primary key' => ['log', 'audit_logs', 'no primary key'],
    'a binary column' => ['attach', 'attachments', 'binary column'],
]);

it('lets a single request write to a table it cannot track', function () {
    expect(Journal::class)
        ->canReceive('log')->once()
        ->canReceive('attach')->once()
        ->mayCrash()
        ->toNever(fn () => false);
});

it('refuses a write it cannot place in a table, such as one inside a common table expression', function () {
    $message = explorationFailure(fn () => expect(Journal::class)
        ->canReceive('rewrite')->concurrently(2)->once()
        ->toNever(fn () => false));

    expect($message)->toContain('writes in a way the simulator cannot track')->toContain('with bumped as')->toContain('onConnection()');
});

it('lets a single request write in a way the simulator cannot track', function () {
    expect(Journal::class)
        ->canReceive('rewrite')->once()
        ->toNever(fn () => false);
});

it('lets the requests read through a common table expression', function () {
    expect(Journal::class)
        ->canReceive('peek')->concurrently(2)->once()
        ->toNever(fn () => false);
});
