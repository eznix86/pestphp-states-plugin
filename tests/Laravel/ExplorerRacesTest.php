<?php

declare(strict_types=1);

use Eznix86\PestStates\Explorer;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Stores;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

function raced(string $method, Rule $rule, int $requests = 2, bool $refusals = true, int $times = 1): Result
{
    $call = new CallSpec($method);
    $call->concurrent = $requests;
    $call->limit = $times;
    $call->exact = $times === 1;

    $spec = new Spec(Order::factory()->pending());
    $spec->testFile = __FILE__;
    $spec->testName = 'race';
    $spec->calls = [$call];
    $spec->mayThrow = $refusals ? [NotAllowed::class] : [];
    $spec->rules = [$rule];

    return (new Explorer($spec, Stores::for($spec), Settings::DEFAULT_MAX_STEPS))->explore();
}

function shippedWithoutPayment(): Rule
{
    return new Rule(RuleKind::Never, fn (Order $order): bool => $order->status === 'shipped' && $order->note !== 'paid');
}

function queriesOf(Result $result): int
{
    return array_sum(array_map(fn ($step): int => count($step->queries), $result->failure?->steps ?? []));
}

it('keeps searching after a rule broke inside a race, to report the failure with the fewest queries', function () {
    $result = raced('shipOrPay', shippedWithoutPayment());

    expect($result->failure?->kind)->toBe(FailureKind::RuleBroken)
        ->and($result->paths)->toBe(3)
        ->and(queriesOf($result))->toBe(4)
        ->and($result->seconds)->toBeLessThan(60);
});

it('stops at once when a rule broke outside a race', function () {
    $result = raced('shipOrPay', shippedWithoutPayment(), 1);

    expect($result->failure?->kind)->toBe(FailureKind::RuleBroken)
        ->and($result->paths)->toBe(2);
});

it('keeps searching after onEveryStep broke inside a race', function () {
    $result = raced('payThenRefund', new Rule(RuleKind::EveryStep, fn (Order $before, Order $after): bool => $before->note !== 'paid' || $after->note === 'paid'));

    expect($result->failure?->kind)->toBe(FailureKind::StepBroken)
        ->and($result->paths)->toBe(7);
});

it('stops at once on an unexpected exception inside a race', function () {
    $result = raced('shipOnlyWhenPaid', new Rule(RuleKind::Never, fn (Order $order): bool => false), 2, false);

    expect($result->failure?->kind)->toBe(FailureKind::Unexpected)
        ->and($result->paths)->toBe(2);
});

it('stops at once when the end state of a race is wrong', function () {
    $result = raced('shipOrPay', new Rule(RuleKind::EndUp, fn (Order $order): bool => false));

    expect($result->failure?->kind)->toBe(FailureKind::EndUpMissed)
        ->and($result->paths)->toBe(2);
});

it('does not go on to longer paths once a race failed and nothing shorter is left', function () {
    $result = raced('shipOrPay', shippedWithoutPayment(), 2, true, 2);

    expect($result->failure?->kind)->toBe(FailureKind::RuleBroken)
        ->and($result->failure->steps)->toHaveCount(1)
        ->and($result->paths)->toBe(3);
});
