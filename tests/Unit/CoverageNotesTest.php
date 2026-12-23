<?php

declare(strict_types=1);

use Eznix86\PestStates\CoverageNotes;
use Eznix86\PestStates\Option;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\FakeSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

function depositSpec(int $values): Spec
{
    $spec = new Spec(stdClass::class);
    $spec->calls = [new CallSpec('deposit', [range(1, $values)])];

    return $spec;
}

function gatewaySpec(): Spec
{
    $spec = new Spec(stdClass::class);
    $spec->fakes[] = $fake = new FakeSpec(PaymentGateway::class);
    $fake->shouldReceive('charge')->mayReturn('ok', 'declined', new TimeoutException);

    return $spec;
}

it('says nothing when every call was allowed and every outcome reached', function () {
    $spec = depositSpec(2);
    $options = Option::allOf($spec);
    $notes = new CoverageNotes($spec, $options);

    foreach ($options as $option) {
        $notes->offer([$option]);
        $notes->allow($option);
    }

    expect($notes->notes(false, []))->toBe([]);
});

it('separates the calls that were refused from the calls that were never offered', function () {
    $spec = depositSpec(3);
    [$allowed, $refused] = Option::allOf($spec);
    $notes = new CoverageNotes($spec, Option::allOf($spec));
    $notes->offer([$allowed, $refused]);
    $notes->allow($allowed);

    expect($notes->notes(false, []))->toBe([
        'Calls never allowed, always refused: deposit(2)',
        'Calls never offered: deposit(3)',
    ]);
});

it('lists the first eight calls and counts the rest', function () {
    $spec = depositSpec(10);

    expect((new CoverageNotes($spec, Option::allOf($spec)))->notes(false, []))->toBe([
        'Calls never offered: deposit(1), deposit(2), deposit(3), deposit(4), deposit(5), deposit(6), deposit(7), deposit(8) and 2 more',
    ]);
});

it('lists a call once however many options share its label', function () {
    $spec = new Spec(stdClass::class);
    $spec->calls = [new CallSpec('deposit', [[1, 1]])];

    expect((new CoverageNotes($spec, Option::allOf($spec)))->notes(false, []))->toBe(['Calls never offered: deposit(1)']);
});

it('names the fake outcomes no run reached', function () {
    $spec = gatewaySpec();
    $notes = new CoverageNotes($spec, []);
    $run = new Run;
    $run->fake(PaymentGateway::class, 'charge', ['ok', 'declined', new TimeoutException], []);
    $notes->absorb($run);

    expect($notes->notes(false, []))->toBe(["Fake outcomes never reached: PaymentGateway::charge → 'declined', PaymentGateway::charge → TimeoutException"]);
});

it('keeps what every run reached', function () {
    $spec = gatewaySpec();
    $notes = new CoverageNotes($spec, []);

    foreach ([1, 0] as $index) {
        $run = new Run([$index]);
        $run->fake(PaymentGateway::class, 'charge', ['ok', 'declined', new TimeoutException], []);
        $notes->absorb($run);
    }

    expect($notes->notes(false, []))->toBe(['Fake outcomes never reached: PaymentGateway::charge → TimeoutException']);
});

it('says that toNeverStall() is not checked when walking at random', function () {
    $spec = depositSpec(1);
    $spec->rules[] = new Rule(RuleKind::Stall);
    $options = Option::allOf($spec);
    $notes = new CoverageNotes($spec, $options);
    $notes->offer($options);
    $notes->allow($options[0]);

    expect($notes->notes(true, []))->toBe(['toNeverStall() is not checked with --random.'])
        ->and($notes->notes(false, []))->toBe([]);
});

it('does not mention toNeverStall() when no rule asks for it', function () {
    $spec = depositSpec(1);
    $options = Option::allOf($spec);
    $notes = new CoverageNotes($spec, $options);
    $notes->offer($options);
    $notes->allow($options[0]);

    expect($notes->notes(true, []))->toBe([]);
});

it('names the exact calls that were offered and never allowed', function () {
    $spec = depositSpec(2);
    $spec->calls[0]->exact = true;
    $spec->calls[0]->limit = 1;
    $spec->calls[] = new CallSpec('withdraw', [[1]]);
    $options = Option::allOf($spec);
    $notes = new CoverageNotes($spec, $options);
    $notes->offer($options);

    expect($notes->refusedCalls())->toBe(['deposit']);
});

it('does not name an exact call that one of its values got through, or one never offered', function () {
    $spec = depositSpec(2);
    $spec->calls[0]->exact = true;
    [$first, $second] = Option::allOf($spec);
    $notes = new CoverageNotes($spec, [$first, $second]);
    $notes->offer([$first]);

    expect($notes->refusedCalls())->toBe([]);

    $notes->offer([$second]);
    $notes->allow($first);

    expect($notes->refusedCalls())->toBe([]);
});

it('leaves out an exact call whose values all got through when another call was refused', function () {
    $spec = depositSpec(2);
    $spec->calls[0]->exact = true;
    $spec->calls[] = $withdraw = new CallSpec('withdraw', [[1]]);
    $withdraw->exact = true;
    $options = Option::allOf($spec);
    $notes = new CoverageNotes($spec, $options);
    $notes->offer($options);
    $notes->allow($options[0]);
    $notes->allow($options[1]);

    expect($notes->refusedCalls())->toBe(['withdraw']);
});
