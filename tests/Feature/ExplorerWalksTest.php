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
use Eznix86\PestStates\Tests\Fixtures\Explorer\Doorman;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Latch;
use Eznix86\PestStates\Tests\Fixtures\Explorer\PlayLog;
use Eznix86\PestStates\Tests\Fixtures\Explorer\Plays;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Walks;

/**
 * @param  list<CallSpec>  $calls
 * @param  list<Rule>  $rules
 */
function walked(array $calls, array $rules, int $count, int $maxSteps = 3): Result
{
    PlayLog::built(0);
    $spec = new Spec(Plays::class);
    $spec->calls = $calls;
    $spec->rules = $rules;

    return (new Explorer($spec, Stores::for($spec), $maxSteps, walks: new Walks($count, 7)))->explore();
}

function goes(?int $limit = null, bool $exact = false): CallSpec
{
    $call = new CallSpec('go');
    $call->limit = $limit;
    $call->exact = $exact;

    return $call;
}

function neverBroken(bool $broken = false): Rule
{
    return new Rule(RuleKind::Never, fn (Plays $plays): bool => $broken);
}

it('plays as many random walks as asked and reports the deepest one', function () {
    $result = walked([goes()], [neverBroken()], 5);

    expect(PlayLog::built())->toBe(5)
        ->and($result->states)->toBe(5)
        ->and($result->paths)->toBe(5)
        ->and($result->steps)->toBe(3);
});

it('reports nothing for zero random walks', function () {
    $result = walked([goes()], [neverBroken()], 0);

    expect(PlayLog::built())->toBe(0)
        ->and($result->states)->toBe(0)
        ->and($result->paths)->toBe(0)
        ->and($result->steps)->toBe(0)
        ->and($result->failure)->toBeNull();
});

it('stops the random walks once every negated rule found its bug', function () {
    $result = walked([goes()], [new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() > 0, negated: true)], 50);

    expect(PlayLog::built())->toBe(1)
        ->and($result->failure)->toBeNull()
        ->and($result->states)->toBe(1);
});

it('keeps walking while a negated rule has found no bug', function () {
    $result = walked([goes()], [new Rule(RuleKind::Never, fn (Plays $plays): bool => false, negated: true)], 4);

    expect(PlayLog::built())->toBe(4)
        ->and($result->failure?->kind)->toBe(FailureKind::BugNotFound)
        ->and($result->notes)->toBe([]);
});

it('stops at the first random walk that breaks a rule', function () {
    $result = walked([goes()], [neverBroken(true)], 50);

    expect(PlayLog::built())->toBe(1)
        ->and($result->failure?->kind)->toBe(FailureKind::RuleBroken)
        ->and($result->states)->toBe(1)
        ->and($result->paths)->toBe(1)
        ->and($result->seconds)->toBeLessThan(60);
});

it('reports counts that no walk can reach, without coverage notes', function () {
    $result = walked([goes(5, true)], [neverBroken()], 3);

    expect($result->failure?->kind)->toBe(FailureKind::CountsUnreachable)
        ->and($result->notes)->toBe([]);
});

it('does not end up-check a random walk that the step limit cut short', function () {
    $result = walked([goes()], [new Rule(RuleKind::EndUp, fn (Plays $plays): bool => false)], 3);

    expect($result->failure)->toBeNull();
});

it('checks an end-up rule where a random walk really ends', function () {
    $result = walked([goes(1)], [new Rule(RuleKind::EndUp, fn (Plays $plays): bool => false)], 3);

    expect($result->failure?->kind)->toBe(FailureKind::EndUpMissed);
});

it('says that toNeverStall is not checked when walking at random', function () {
    $result = walked([goes()], [new Rule(RuleKind::Stall)], 2);

    expect($result->failure)->toBeNull()
        ->and($result->notes)->toBe(['toNeverStall() is not checked with --random.'])
        ->and($result->seconds)->toBeLessThan(60);
});

it('does not read liveness conditions while walking at random', function () {
    $reads = 0;
    $rule = new Rule(RuleKind::Eventually, function (Plays $plays) use (&$reads): bool {
        $reads++;

        return true;
    });

    walked([goes(1)], [$rule], 2);

    expect($reads)->toBe(0);
});

it('counts a fake outcome as reached once any random walk drew it', function () {
    Settings::$random = true;
    Settings::$seed = 3;
    Settings::$walks = 60;

    expect(Doorman::class)
        ->fake(Latch::class, fn ($fake) => $fake->shouldReceive('open')->mayReturn(false, true))
        ->canReceive('enter')
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (Doorman $doorman) => false);

    expect(lastExploration()->notes)->toBe([]);
});

it('does not call counts unreachable when random walks stop on a negated bug', function () {
    $rule = new Rule(RuleKind::Never, fn (Plays $plays): bool => $plays->steps() > 0, negated: true);
    $result = walked([goes(2, true)], [$rule], 50);

    expect(PlayLog::built())->toBe(1)
        ->and($result->failure)->toBeNull();
});
