<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Account;
use Eznix86\PestStates\Tests\Support;
use Illuminate\Support\Facades\DB;

function transferWithCrash(string $method): Closure
{
    return fn () => expect(Account::factory()->withPeer())
        ->canReceive($method)->with([2], [50])->once()
        ->mayCrash()
        ->toNever(fn (Account $account) => Account::total() !== 200);
}

it('finds money lost when a transfer without a transaction crashes half way', function () {
    $message = explorationFailure(transferWithCrash('sendTo'));

    expect($message)
        ->toContain('1  sendTo(2, 50)')
        ->toContain('balance: 50')
        ->toContain('#1  update accounts set balance = balance - 50 where accounts.id = 1')
        ->toContain('#1  crashed before: update accounts set balance = balance + 50 where accounts.id = 2');
});

it('keeps the money whole when the transfer runs in a transaction, whenever it crashes', function () {
    transferWithCrash('safeSendTo')();
});

it('rolls back the crashed request and does not count a crash that changed nothing as a bug', function () {
    $message = explorationFailure(fn () => expect(Account::factory()->withPeer())
        ->canReceive('safeSendTo')->with([2], [50])->once()
        ->mayCrash()
        ->not->toNever(fn (Account $account) => Account::total() !== 200));

    expect($message)->toContain('not->toNever found no bug');
});

it('explores the half-done state a crash leaves behind, and none when the work was rolled back', function (string $method, int $states) {
    expect(Account::factory()->withPeer())
        ->canReceive($method)->with([2], [50])->twice()
        ->mayCrash()
        ->maxSteps(2)
        ->toNever(fn (Account $account) => $account->balance < 0);

    expect(lastExploration()->states)->toBe($states);
})->with([
    'no transaction' => ['sendTo', 4],
    'in a transaction' => ['safeSendTo', 3],
]);

it('leaves no open transaction behind after a crash', function () {
    $level = DB::transactionLevel();

    explorationFailure(transferWithCrash('sendTo'));

    expect(DB::transactionLevel())->toBe($level)->and(Account::query()->count())->toBe(0);
});

it('writes a replay of the crash that fails in a nested process and passes once the transfer is wrapped in a transaction', function () {
    Settings::$writeReplays = true;
    explorationFailure(transferWithCrash('sendTo'));
    $file = glob(Support::replayFolder().'/*.php')[0];

    expect(file_get_contents($file))->toContain("->call('sendTo', 2, 50)->interleave([1, -1], ['update accounts', 'update accounts'])");

    [$red, $output] = Support::pest([$file]);

    expect($red)->toBeGreaterThan(0)->and($output)->toContain('crashed before: update accounts set balance = balance + 50');

    file_put_contents($file, str_replace("'sendTo'", "'safeSendTo'", (string) file_get_contents($file)));

    [$green] = Support::pest([$file]);

    expect($green)->toBe(0);
});

it('writes a replay that replays a crash after a step that did not crash, with no divergence', function () {
    Settings::$writeReplays = true;
    explorationFailure(fn () => expect(Account::factory()->withPeer())
        ->canReceive('safeSendTo')->with([2], [50])->once()
        ->canReceive('sendTo')->with([2], [50])->once()
        ->mayCrash()
        ->toEndUp(fn (Account $account) => Account::total() === 200));
    $file = glob(Support::replayFolder().'/*.php')[0];

    [$red, $output] = Support::pest([$file]);

    expect(file_get_contents($file))->toContain("->call('safeSendTo', 2, 50)->interleave(")
        ->and($red)->toBeGreaterThan(0)
        ->and($output)->toContain('crashed before: update accounts set balance = balance + 50')
        ->and($output)->not->toContain('stopped fitting');
});
