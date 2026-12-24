<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Invocation;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Illuminate\Foundation\Application;

final class Calls
{
    public function injected(PaymentGateway $gateway, int $cents): void {}

    public function only(PaymentGateway $gateway): void {}

    public function scalars(int $amount, int $fee = 0): void {}

    public function givenObject(DateTimeImmutable $at): void {}

    public function afterScalar(int $a, PaymentGateway $gateway): void {}

    public function untyped($a, PaymentGateway $gateway): void {}

    public function unioned(int|string $a, PaymentGateway $gateway): void {}

    public function mixed(Application $app, string $a, string $b): void {}
}

function invocation(): Invocation
{
    $app = new Application(sys_get_temp_dir());
    $app->instance(PaymentGateway::class, Mockery::mock(PaymentGateway::class));

    return new Invocation($app);
}

it('fills the last parameters with the given values and injects the leading services', function () {
    $arguments = invocation()->arguments(new Calls, 'injected', [250]);

    expect($arguments)->toHaveCount(2)->and($arguments[0])->toBeInstanceOf(PaymentGateway::class)->and($arguments[1])->toBe(250);
});

it('injects every parameter when nothing is given', function () {
    expect(invocation()->arguments(new Calls, 'only', []))->toHaveCount(1);
});

it('fills the first parameters when the leading ones are not services', function () {
    expect(invocation()->arguments(new Calls, 'scalars', [100]))->toBe([100]);
});

it('keeps a given object for a class-typed parameter', function () {
    $at = new DateTimeImmutable;

    expect(invocation()->arguments(new Calls, 'givenObject', [$at]))->toBe([$at]);
});

it('injects only as many services as there are free parameters', function () {
    $arguments = invocation()->arguments(new Calls, 'mixed', ['a', 'b']);

    expect($arguments)->toHaveCount(3)->and($arguments[0])->toBeInstanceOf(Application::class)->and(array_slice($arguments, 1))->toBe(['a', 'b']);
});

it('hands the values through when the method does not exist', function () {
    expect(invocation()->arguments(new Calls, 'missing', [1, 2]))->toBe([1, 2]);
});

it('calls the method with the built arguments', function () {
    $service = new class
    {
        public ?int $seen = null;

        public function take(PaymentGateway $gateway, int $cents): int
        {
            return $this->seen = $cents;
        }
    };

    expect(invocation()->call($service, 'take', [7]))->toBe(7);
});

it('stops injecting at the first parameter that is not a service', function (string $method) {
    expect(invocation()->arguments(new Calls, $method, []))->toBe([]);
})->with(['afterScalar', 'untyped', 'unioned']);

it('hands the values through when there are more of them than parameters', function () {
    expect(invocation()->arguments(new Calls, 'only', [1, 2]))->toBe([1, 2]);
});

it('injects nothing when there are more values than parameters', function () {
    expect(invocation()->arguments(new Calls, 'injected', [1, 2, 3]))->toBe([1, 2, 3]);
});

it('does not inject a type the container cannot build', function () {
    expect(invocation()->arguments(new class
    {
        public function take(Closure $callback): void {}
    }, 'take', []))->toBe([]);
});
