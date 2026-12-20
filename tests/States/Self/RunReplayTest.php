<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Self\RunReplay;

function recordedChoices(): Closure
{
    return fn () => expect(RunReplay::class)
        ->canReceive('pick')->with([0, 1, 2])->atMost()->times(5)
        ->maxSteps(5);
}

it('replays the recorded choices of a Run with the same labels and choices', function () {
    recordedChoices()()
        ->toNever(fn (RunReplay $run) => $run->replayedRunDiffers());
});

it('replays the recorded choices of a Run through a ScriptedRun with the same labels and choices', function () {
    recordedChoices()()
        ->toNever(fn (RunReplay $run) => $run->scriptedReplayDiffers());
});
