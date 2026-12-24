<?php

declare(strict_types=1);

use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\DatabaseStore;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Notifier;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Pager;
use Eznix86\PestStates\Tests\Fixtures\Scenario\PingScenario;

function fingerprintAfterCharges(string $subject, array $outcomeIndexes): string
{
    $fake = new FakeSpec(PaymentGateway::class);
    $fake->shouldReceive('charge')->mayReturn('ok', 'declined');
    $spec = new Spec($subject);
    $spec->calls = [new CallSpec('ping')];
    $spec->fakes = [$fake];
    $store = new DatabaseStore;
    $store->start($spec, new Run($outcomeIndexes));

    try {
        foreach ($outcomeIndexes as $ignored) {
            app(PaymentGateway::class)->charge(1, 'k');
        }

        return $store->fingerprint();
    } finally {
        $store->stop();
    }
}

it('tells a scenario with one fake call from the same scenario with none', function () {
    expect(fingerprintAfterCharges(PingScenario::class, [0]))->not->toBe(fingerprintAfterCharges(PingScenario::class, []));
});

it('tells how often a scenario called a fake', function () {
    expect(fingerprintAfterCharges(PingScenario::class, [0, 0]))->not->toBe(fingerprintAfterCharges(PingScenario::class, [0]));
});

it('tells which outcome a fake returned to a scenario', function () {
    expect(fingerprintAfterCharges(PingScenario::class, [0]))->not->toBe(fingerprintAfterCharges(PingScenario::class, [1]));
});

it('gives a scenario the same fingerprint whatever the order of the fake calls', function () {
    expect(fingerprintAfterCharges(PingScenario::class, [0, 1]))->toBe(fingerprintAfterCharges(PingScenario::class, [1, 0]));
});

it('keeps the fingerprint of a subject that is not a scenario when a fake is called', function () {
    expect(fingerprintAfterCharges(Counter::class, [0, 1]))->toBe(fingerprintAfterCharges(Counter::class, []));
});

function fingerprintAfterNotifying(string $class, string $method): string
{
    $notifier = new FakeSpec(Notifier::class);
    $notifier->shouldReceive('send')->mayReturn(null);
    $notifier->shouldReceive('cancel')->mayReturn(null);
    $pager = new FakeSpec(Pager::class);
    $pager->shouldReceive('send')->mayReturn(null);
    $spec = new Spec(PingScenario::class);
    $spec->calls = [new CallSpec('ping')];
    $spec->fakes = [$notifier, $pager];
    $store = new DatabaseStore;
    $store->start($spec, new Run([0]));

    try {
        app($class)->{$method}();

        return $store->fingerprint();
    } finally {
        $store->stop();
    }
}

it('tells two methods of one fake apart', function () {
    expect(fingerprintAfterNotifying(Notifier::class, 'send'))->not->toBe(fingerprintAfterNotifying(Notifier::class, 'cancel'));
});

it('tells the same method name on two fakes apart', function () {
    expect(fingerprintAfterNotifying(Notifier::class, 'send'))->not->toBe(fingerprintAfterNotifying(Pager::class, 'send'));
});
