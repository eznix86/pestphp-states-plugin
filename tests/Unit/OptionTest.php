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
