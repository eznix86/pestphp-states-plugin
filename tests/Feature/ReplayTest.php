<?php

declare(strict_types=1);

use Eznix86\PestStates\Report\ReplayWriter;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Gate;
use Eznix86\PestStates\Tests\Fixtures\Invoice;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Shipment;
use Eznix86\PestStates\Tests\Fixtures\Splitter;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Eznix86\PestStates\Tests\Fixtures\Wallet;
use Eznix86\PestStates\Tests\Support;
use PHPUnit\Framework\ExpectationFailedException;

function doubleCharge(): Closure
{
    return fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $c) => $c->chargeCount() > 1);
}

it('charges twice', function () {
    Settings::$writeReplays = true;

    $message = explorationFailure(doubleCharge());
    $file = Support::replayFolder().'/ReplayChargesTwiceTest.php';

    expect($message)->toContain('Saved replay: '.substr($file, strlen(dirname(__DIR__, 2)) + 1))
        ->and($file)->toBeFile();

    expect(file_get_contents($file))
        ->toContain("it('replay: charges twice', function () {")
        ->toContain('replay(\Eznix86\PestStates\Tests\Fixtures\Checkout::class)')
        ->toContain("->fake(\\Eznix86\\PestStates\\Tests\\Fixtures\\PaymentGateway::class, ['charge' => [new \\Eznix86\\PestStates\\Tests\\Fixtures\\TimeoutException, 'ok']])")
        ->toContain('->mayThrow(\Eznix86\PestStates\Tests\Fixtures\NotAllowed::class)')
        ->toContain("->call('pay', 100)")
        ->toContain("->call('retry', 100)")
        ->toContain('->toNever(fn (Checkout $c) => $c->chargeCount() > 1);')
        ->toContain('use Eznix86\PestStates\Tests\Fixtures\Checkout;');
});

it('writes nothing when replays are off', function () {
    $message = explorationFailure(doubleCharge());

    expect($message)->not->toContain('Saved replay')
        ->and(is_dir((string) Settings::folders()->replayFolder()))->toBeFalse();
});

it('writes a replay that fails on the buggy code and passes on the fixed code', function () {
    Settings::$writeReplays = true;
    explorationFailure(doubleCharge());
    $file = glob(Support::replayFolder().'/*.php')[0];

    [$red, $redOutput] = Support::pest([$file]);

    expect($red)->toBeGreaterThan(0)
        ->and($redOutput)->toContain('toNever broken, after 2 steps')
        ->and($redOutput)->toContain("PaymentGateway::charge → 'ok'");

    $fixed = str_replace('replay(\Eznix86\PestStates\Tests\Fixtures\Checkout::class)', 'replay(\Eznix86\PestStates\Tests\Fixtures\Checkout::class)->with(idempotent: true)', (string) file_get_contents($file));
    file_put_contents($file, $fixed);

    [$green] = Support::pest([$file]);

    expect($green)->toBe(0);
});

it('writes replays for a stuck state, a missed end and an unexpected exception', function (Closure $exploration, string $expected) {
    Settings::$writeReplays = true;
    explorationFailure($exploration);
    $file = glob(Support::replayFolder().'/*.php')[0];

    [$code, $output] = Support::pest([$file]);

    expect($code)->toBeGreaterThan(0)->and($output)->toContain($expected);
})->with([
    'stuck' => [
        fn () => expect(Gate::class)->with(jams: true)->canReceive('coin')->canReceive('push')->mayThrow(NotAllowed::class)->toNeverStall(),
        'In this state coin() and push() all throw',
    ],
    'missed end' => [
        fn () => expect(Shipment::class)->canReceive('pack')->maxSteps(1)->toEndUp(fn (Shipment $s) => $s->isShipped()),
        'toEndUp',
    ],
    'unexpected' => [
        fn () => expect(Splitter::class)->canReceive('split')->with([0])->toNever(fn () => false),
        'Division by zero',
    ],
]);

it('names the replay after the test file and the test', function () {
    $spec = new Spec(Wallet::class);
    $spec->testFile = '/app/tests/States/CheckoutTest.php';
    $spec->testName = 'it never charges twice';
    Settings::folders()->replay = null;

    expect((new ReplayWriter)->path($spec))->toBe('/app/tests/States/Replays/CheckoutNeverChargesTwiceTest.php');
});

it('writes the replay in the replay folder when one is set', function () {
    $spec = new Spec(Wallet::class);
    $spec->testFile = '/app/tests/States/CheckoutTest.php';
    $spec->testName = 'it never charges twice';
    Settings::folders()->replay = '/elsewhere/replays';

    expect((new ReplayWriter)->path($spec))->toBe('/elsewhere/replays/CheckoutNeverChargesTwiceTest.php');
});

it('replays a path and fails the rule with the trace', function () {
    $message = explorationFailure(fn () => replay(Wallet::class)
        ->call('deposit', 5)
        ->call('withdraw', 10)
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)->toContain('2  withdraw(10)')->toContain('balance: -5');

    replay(Wallet::class)->call('withdraw', 3)->toNever(fn (Wallet $w) => $w->balance() < -5);
});

it('hands out the fake outcomes in order and stubs helpers on the subject class', function () {
    $message = explorationFailure(fn () => replay(Invoice::class)
        ->fake(Invoice::class, ['fetchRate' => [1.2]])
        ->call('finalize')
        ->toNever(fn (Invoice $i) => $i->total() > 110));

    expect($message)->toContain('Invoice::fetchRate → 1.2');
});

it('fails a replay whose call is refused', function () {
    expect(fn () => replay(Gate::class)->call('push')->mayThrow(NotAllowed::class)->toNever(fn () => false))
        ->toThrow(ExpectationFailedException::class, 'call refused');
});

it('replays a stuck state and lets unless mark it terminal', function () {
    $stuck = fn (?Closure $unless) => fn () => replay(Gate::class)
        ->with(jams: true)
        ->call('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall([['coin', []], ['push', []]], $unless);

    expect(explorationFailure($stuck(null)))->toContain('In this state coin() and push() all throw');

    $stuck(fn (Gate $gate) => $gate->isJammed())();
});

it('writes unless into the replay of a stuck state', function () {
    Settings::$writeReplays = true;

    explorationFailure(fn () => expect(Gate::class)
        ->with(jams: true)
        ->canReceive('coin')
        ->canReceive('push')
        ->mayThrow(NotAllowed::class)
        ->toNeverStall(unless: fn (Gate $gate) => ! $gate->isJammed()));

    expect(file_get_contents(glob(Support::replayFolder().'/*.php')[0]))->toContain('unless: fn (Gate $gate) => ! $gate->isJammed())');
});

it('refuses a replay that ends with a whenever() and no toEndUp()', function () {
    expect(fn () => replay(Wallet::class)->call('deposit', 1)->whenever(fn (Wallet $w) => true)->toNever(fn (Wallet $w) => false))
        ->toThrow(LogicException::class, 'whenever() must be followed by toEndUp() or toEventually().');
});

it('refuses a replay mayThrow() that is not an exception class', function () {
    expect(fn () => replay(Wallet::class)->call('deposit', 1)->mayThrow(Wallet::class))
        ->toThrow(LogicException::class, 'mayThrow() takes exception classes, ['.Wallet::class.'] is not one.');
});
