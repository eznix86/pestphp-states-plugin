<?php

declare(strict_types=1);

use Eznix86\PestStates\Explorer;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Stores;
use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Doorman;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Latch;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Plays;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Sealed;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Thrower;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Pest\Expectation;

/**
 * @param  list<CallSpec>  $calls
 * @param  list<Rule>  $rules
 */
function searchedPlays(array $calls, array $rules, int $maxSteps = 3, string $subject = Plays::class): Result
{
    $spec = new Spec($subject);
    $spec->calls = $calls;
    $spec->rules = $rules;
    $spec->mayThrow = [NotAllowed::class];

    return (new Explorer($spec, Stores::for($spec), $maxSteps))->explore();
}

function calling(string $method, ?int $limit = null, bool $exact = false): CallSpec
{
    $call = new CallSpec($method);
    $call->limit = $limit;
    $call->exact = $exact;

    return $call;
}

function endsUpWrong(): Rule
{
    return new Rule(RuleKind::EndUp, fn (Plays $plays): bool => false);
}

it('reports unreachable counts instead of checking an end state that the counts forbid', function () {
    $result = searchedPlays([calling('go', 1, true)], [endsUpWrong()], 0);

    expect($result->failure?->kind)->toBe(FailureKind::CountsUnreachable);
});

it('names only the exact counts when the counts cannot be reached', function () {
    $result = searchedPlays([calling('go', 9, true), calling('rest', 2)], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false)]);

    expect($result->failure?->kind)->toBe(FailureKind::CountsUnreachable)
        ->and($result->failure->exactCalls)->toBe(['go' => 9])
        ->and($result->notes)->toBe([]);
});

it('does not call counts unreachable because the search stopped on a bug before it reached them', function () {
    $result = searchedPlays([calling('go', 2, true)], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() > 0, negated: true)]);

    expect($result->failure)->toBeNull()
        ->and($result->paths)->toBe(3);
});

it('reports unreachable counts even when every negated rule found its bug', function () {
    $result = searchedPlays([calling('go', 9, true), calling('rest')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->rests() > 0, negated: true)]);

    expect($result->failure?->kind)->toBe(FailureKind::CountsUnreachable);
});

it('stops the search as soon as every negated rule found its bug', function () {
    $result = searchedPlays([calling('go'), calling('rest')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() > 0, negated: true)], 6);

    expect($result->failure)->toBeNull()
        ->and($result->paths)->toBe(2)
        ->and($result->states)->toBe(2)
        ->and($result->seconds)->toBeLessThan(60);
});

it('stops the search at the first broken rule and counts the paths it took', function () {
    $result = searchedPlays([calling('go'), calling('rest')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() > 1)], 6);

    expect($result->failure?->kind)->toBe(FailureKind::RuleBroken)
        ->and($result->failure->steps)->toHaveCount(2)
        ->and($result->paths)->toBe(4)
        ->and($result->states)->toBe(3)
        ->and($result->seconds)->toBeLessThan(60);
});

it('reports a stall when every call is refused in a reachable state', function () {
    $result = searchedPlays([calling('open')], [new Rule(RuleKind::Stall)], 3, Sealed::class);

    expect($result->failure?->kind)->toBe(FailureKind::Stalled)
        ->and($result->seconds)->toBeLessThan(60);
});

it('times a search that passes', function () {
    $result = searchedPlays([calling('go', 1)], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false)]);

    expect($result->failure)->toBeNull()
        ->and($result->seconds)->toBeLessThan(60);
});

function doorman(bool ...$outcomes): Expectation
{
    return expect(Doorman::class)
        ->fake(Latch::class, fn ($fake) => $fake->shouldReceive('open')->mayReturn(...$outcomes))
        ->canReceive('enter')
        ->mayThrow(NotAllowed::class);
}

it('does not call a state stalled when another outcome of the same call is allowed', function () {
    doorman(false, true)->toNeverStall();

    expect(lastExploration()->notes)->toBe([]);
});

it('calls a state stalled when every outcome of the only call is refused', function () {
    $message = explorationFailure(fn () => doorman(false, false)->toNeverStall());

    expect($message)->toContain('toNeverStall');
});

function throwing(string $method, string $refusal): Result
{
    $spec = new Spec(Thrower::class);
    $spec->calls = [calling($method, 1)];
    $spec->mayThrow = [$refusal];
    $spec->rules = [new Rule(RuleKind::Never, fn (Thrower $thrower): bool => false)];

    return (new Explorer($spec, Stores::for($spec), 3))->explore();
}

it('reports a deadlock even when the test lists its parent class as a refusal', function () {
    expect(throwing('stall', RuntimeException::class)->failure?->kind)->toBe(FailureKind::Deadlocked);
});

it('drops a pruned path even when the test lists its parent class as a refusal', function () {
    $result = throwing('prune', RuntimeException::class);

    expect($result->failure)->toBeNull()
        ->and($result->paths)->toBe(1);
});

it('keeps a refused call that moved the state as a step of the path', function () {
    $result = throwing('refuse', NotAllowed::class);

    expect($result->failure)->toBeNull()
        ->and($result->paths)->toBe(2);
});

it('reports no step when the very first state already fails', function () {
    $result = searchedPlays([calling('go', 0)], [endsUpWrong()], 3);

    expect($result->failure?->kind)->toBe(FailureKind::EndUpMissed)
        ->and($result->steps)->toBe(0);
});

it('reports the deepest path of a search that passes', function () {
    $result = searchedPlays([calling('go')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false)], 3);

    expect($result->failure)->toBeNull()
        ->and($result->steps)->toBe(3)
        ->and($result->complete)->toBeFalse();
});

it('is complete when every path ends by itself', function () {
    $result = searchedPlays([calling('go', 3, true)], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false)], 3);

    expect($result->failure)->toBeNull()
        ->and($result->complete)->toBeTrue();
});

it('is complete when a call changes nothing', function () {
    $result = searchedPlays([calling('noop')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false)], 2);

    expect($result->failure)->toBeNull()
        ->and($result->complete)->toBeTrue();
});

it('reports the first declared call when several calls break the rule at the same depth', function () {
    $result = searchedPlays([calling('go'), calling('rest')], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() + $plays->rests() > 0)], 3);

    expect($result->failure?->steps[0]->method)->toBe('go')
        ->and($result->failure->steps)->toHaveCount(1);
});

it('tries the calls before the other outcomes of a fake when both break the rule at the same depth', function () {
    $message = explorationFailure(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok', 'declined'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('cancel')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $c) => $c->log() === ['declined'] || ($c->isSettled() && ! $c->isPaid())));

    expect($message)->toContain('1  cancel()')->not->toContain("charge → 'declined'");
});

it('reports the shorter failure when a fake outcome breaks the rule in one step and the usual outcomes in two', function () {
    $message = explorationFailure(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn(new TimeoutException, 'declined'))
        ->canReceive('pay')->with([100])->once()
        ->canReceive('retry')->with([100])->atMost()->times(2)
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Checkout $c) => $c->chargeCount() > 1 || $c->log() === ['declined']));

    expect($message)->toContain('after 1 step')->toContain("PaymentGateway::charge → 'declined'");
});
