<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Autowire;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;

final class NeedsEverything
{
    public function __construct(
        public readonly PaymentGateway $gateway,
        public readonly Hashed $hashed,
        public readonly int $retries = 3,
        public readonly ?string $label = null,
    ) {}
}

final class Hashed
{
    public function __construct(public readonly string $salt = 'pepper') {}
}

final class NeedsAnInt
{
    public function __construct(public readonly int $count) {}
}

function gatewayFake(): PaymentGateway
{
    return Mockery::mock(PaymentGateway::class);
}

it('gives a constructor parameter the service the resolver knows', function () {
    $gateway = gatewayFake();
    $autowire = new Autowire(fn (string $type): ?object => $type === PaymentGateway::class ? $gateway : null);

    $built = $autowire->make(NeedsEverything::class);

    expect($built->gateway)->toBe($gateway);
});

it('builds a class the resolver does not know, and falls back to default values', function () {
    $autowire = new Autowire(fn (string $type): ?object => $type === PaymentGateway::class ? gatewayFake() : null);

    $built = $autowire->make(NeedsEverything::class);

    expect($built->hashed->salt)->toBe('pepper')
        ->and($built->retries)->toBe(3)
        ->and($built->label)->toBeNull();
});

it('prefers a given value, by position or by name, to anything it could resolve', function () {
    $autowire = new Autowire(fn (string $type): ?object => $type === PaymentGateway::class ? gatewayFake() : null);

    $byPosition = $autowire->make(NeedsEverything::class, [2 => 9]);
    $byName = $autowire->make(NeedsEverything::class, ['label' => 'named']);

    expect($byPosition->retries)->toBe(9)
        ->and($byName->label)->toBe('named');
});

it('lists the constructor arguments of a class in order', function () {
    $autowire = new Autowire(fn (): ?object => null);

    expect($autowire->arguments(Hashed::class, ['salt' => 'x']))->toBe(['x'])
        ->and($autowire->arguments(Hashed::class, []))->toBe(['pepper']);
});

it('says what to do when a parameter has no value', function () {
    $autowire = new Autowire(fn (): ?object => null);

    expect(fn () => $autowire->make(NeedsAnInt::class))
        ->toThrow(InvalidArgumentException::class, 'Cannot build [NeedsAnInt]: no value for constructor parameter $count. Pass it with with(), or fake its type.');
});

it('says what to do when an interface has no fake', function () {
    $autowire = new Autowire(fn (): ?object => null);

    expect(fn () => $autowire->make(NeedsEverything::class))
        ->toThrow(InvalidArgumentException::class, 'no value for constructor parameter $gateway');
});
