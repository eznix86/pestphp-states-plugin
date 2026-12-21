<?php

declare(strict_types=1);

use Eznix86\PestStates\OtherOrders;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Outcome;
use Eznix86\PestStates\Result\Status;
use Eznix86\PestStates\ScriptedRun;
use Eznix86\PestStates\SizeGuard;
use Eznix86\PestStates\StateSpaceTooLarge;

function recordedThatNeverFits(): ScriptedRun
{
    $run = new ScriptedRun([], [], [[9, 9]]);
    $run->beginStep();
    $run->choose('schedule', [1, 2]);
    $run->choose('schedule', [1, 2, 3]);

    return $run;
}

function searching(Closure $fails, ?array &$played = null, ?SizeGuard $guard = null): OtherOrders
{
    $played = [];

    return new OtherOrders(
        4,
        fn (array $forced): ScriptedRun => new ScriptedRun([], [], [[9, 9]], forced: $forced),
        function (ScriptedRun $run) use ($fails, &$played): Outcome {
            $run->beginStep();
            $run->choose('schedule', [1, 2]);
            $run->choose('schedule', [1, 2, 3]);
            $played[] = $run->forced();

            return new Outcome(Status::PathEnd, [], [], [], failure: $fails($run->forced()) ? new Failure(FailureKind::Refused, []) : null);
        },
        $guard ?? new SizeGuard,
    );
}

it('tries every other order, the last branch first, and finds none when none fails', function () {
    $found = searching(fn (array $forced): bool => false, $played)->search(recordedThatNeverFits());

    expect($found)->toBeNull()
        ->and($played)->toBe([[1 => 2], [1 => 1], [0 => 1], [0 => 1, 1 => 2], [0 => 1, 1 => 1]]);
});

it('returns the first other order that breaks the rule, with the query where the recorded order stopped fitting', function () {
    $found = searching(fn (array $forced): bool => $forced === [1 => 1], $played)->search(recordedThatNeverFits());

    expect($found?->failure?->kind)->toBe(FailureKind::Refused)
        ->and($found?->drift)->toBe('The recorded order stopped fitting at query 1. This other order breaks the rule.')
        ->and($played)->toBe([[1 => 2], [1 => 1]]);
});

it('does not branch again on a position it already forced', function () {
    $recorded = new ScriptedRun([], [], [[9]]);
    $recorded->beginStep();
    $recorded->choose('schedule', [1, 2]);
    $played = [];

    $found = (new OtherOrders(
        1,
        fn (array $forced): ScriptedRun => new ScriptedRun([], [], [[9]], forced: $forced),
        function (ScriptedRun $run) use (&$played): Outcome {
            $run->beginStep();
            $run->choose('schedule', [1, 2]);
            $played[] = $run->forced();

            return new Outcome(Status::PathEnd, [], [], []);
        },
    ))->search($recorded);

    expect($found)->toBeNull()->and($played)->toBe([[0 => 1]]);
});

it('stops when the other orders outgrow the size guard', function () {
    $search = function () use (&$played) {
        searching(fn (array $forced): bool => false, $played, new SizeGuard(2))->search(recordedThatNeverFits());
    };

    expect($search)->toThrow(StateSpaceTooLarge::class, '3 states explored at depth 4')
        ->and($played)->toHaveCount(2);
});
