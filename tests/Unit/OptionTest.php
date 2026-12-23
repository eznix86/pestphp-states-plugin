<?php

declare(strict_types=1);

use Eznix86\PestStates\Option;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;

function transferSpec(): Spec
{
    $transfer = new CallSpec('transfer', [['alice', 'bob'], [1]]);
    $transfer->limit = 2;
    $transfer->concurrent = 3;

    $spec = new Spec(stdClass::class);
    $spec->calls = [$transfer, new CallSpec('cancel')];

    return $spec;
}

it('makes one option per combination of arguments, numbered in order', function () {
    $options = Option::allOf(transferSpec());

    expect(array_map(fn (Option $option): array => [$option->id, $option->call, $option->method, $option->arguments], $options))->toBe([
        [0, 0, 'transfer', ['alice', 1]],
        [1, 0, 'transfer', ['bob', 1]],
        [2, 1, 'cancel', []],
    ]);
});

it('knows when its call reached the limit', function () {
    [$transfer, , $cancel] = Option::allOf(transferSpec());

    expect($transfer->limitReached(1))->toBeFalse()
        ->and($transfer->limitReached(2))->toBeTrue()
        ->and($cancel->limitReached(100))->toBeFalse();
});

it('turns into a step with its arguments and its concurrent requests', function () {
    $step = Option::allOf(transferSpec())[1]->step();

    expect([$step->method, $step->arguments, $step->times, $step->job])->toBe(['transfer', ['bob', 1], 3, null]);
});

it('describes a call by its method and arguments, and a job by its class, position and label', function () {
    $job = Option::job(['class' => 'ChargeOrder', 'position' => 2, 'label' => 'job ChargeOrder']);

    expect(Option::allOf(transferSpec())[0]->described())->toBe(['method' => 'transfer', 'arguments' => ['alice', 1]])
        ->and($job->described())->toBe(['method' => 'job', 'arguments' => ['ChargeOrder', 2, 'job ChargeOrder']]);
});

it('turns a job into a step that names the job', function () {
    $step = Option::job(['class' => 'ChargeOrder', 'position' => 2, 'label' => 'job ChargeOrder'])->step();

    expect([$step->method, $step->job, $step->label, $step->position])->toBe(['job', 'ChargeOrder', 'job ChargeOrder', 2]);
});

it('labels a call the way the trace prints it', function () {
    expect(Option::allOf(transferSpec())[0]->label())->toBe("transfer('alice', 1)");
});

function racingSpec(?string $with = 'cancel'): Spec
{
    $charge = new CallSpec('charge', [[10, 20]]);
    $charge->with = $with;

    $spec = new Spec(stdClass::class);
    $spec->calls = [$charge, new CallSpec('cancel', [['soft', 'hard']]), new CallSpec('close')];

    return $spec;
}

it('pairs every value of the call with every value of the call it races', function () {
    $options = Option::allOf(racingSpec());

    expect(array_map(fn (Option $option): array => [$option->times, $option->racers], array_slice($options, 0, 4)))->toBe([
        [2, [['method' => 'charge', 'arguments' => [10]], ['method' => 'cancel', 'arguments' => ['soft']]]],
        [2, [['method' => 'charge', 'arguments' => [10]], ['method' => 'cancel', 'arguments' => ['hard']]]],
        [2, [['method' => 'charge', 'arguments' => [20]], ['method' => 'cancel', 'arguments' => ['soft']]]],
        [2, [['method' => 'charge', 'arguments' => [20]], ['method' => 'cancel', 'arguments' => ['hard']]]],
    ])->and($options)->toHaveCount(7)
        ->and($options[0]->label())->toBe('charge(10) + cancel(\'soft\')')
        ->and($options[0]->step()->request(2))->toBe(['method' => 'cancel', 'arguments' => ['soft']]);
});

it('keeps the plain call of a method that another call races', function () {
    expect(array_map(fn (Option $option): string => $option->label(), array_slice(Option::allOf(racingSpec()), 4)))
        ->toBe(['cancel(\'soft\')', 'cancel(\'hard\')', 'close()']);
});

it('refuses a race with a method that is not listed, with itself, or with another race', function (Closure $change, string $message) {
    $spec = racingSpec();
    $change($spec);

    expect(fn () => Option::allOf($spec))->toThrow(LogicException::class, $message);
})->with([
    'an unknown method' => [fn (Spec $spec) => $spec->calls[0]->with = 'refund', "needs canReceive('refund') in the same chain."],
    'its own method' => [fn (Spec $spec) => $spec->calls[0]->with = 'charge', 'names its own call: use concurrently(2).'],
    'a call that races too' => [function (Spec $spec) {
        $spec->calls[1]->concurrent = 2;
    }, "needs a plain canReceive('cancel'), without concurrently()."],
]);
