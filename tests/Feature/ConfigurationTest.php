<?php

declare(strict_types=1);

use Eznix86\PestStates\Folders;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Support;

it('defaults to 6 steps outside configured folders', function () {
    expect(Settings::maxSteps('/nowhere/OtherTest.php', null))->toBe(6);
});

it('picks the deepest configured folder for a test file', function () {
    $folders = new Folders;
    $folders->add('/virtual/states', 3);
    $folders->add('/virtual/states/deep', 9);

    expect($folders->maxSteps('/virtual/states/ATest.php', null))->toBe(3)
        ->and($folders->maxSteps('/virtual/states/deep/BTest.php', null))->toBe(9)
        ->and($folders->maxSteps('/virtual/states-other/CTest.php', null))->toBe(6);
});

it('lets the test and then the command line override the folder', function () {
    $inFolder = dirname(__DIR__).'/States/ATest.php';

    expect(Settings::maxSteps($inFolder, null))->toBe(4)
        ->and(Settings::maxSteps($inFolder, 8))->toBe(8);

    Settings::$stepsOverride = 2;

    expect(Settings::maxSteps($inFolder, 8))->toBe(2);
});

it('refuses a folder that does not exist', function () {
    expect(fn () => states()->in('NoSuchFolder'))->toThrow(LogicException::class, 'The folder [NoSuchFolder] does not exist');
});

it('returns every per-run flag to its default on reset', function () {
    Settings::$stepsOverride = 2;
    Settings::$random = true;
    Settings::$seed = 7;
    Settings::$walks = 3;
    Settings::$writeReplays = false;
    Settings::reset();

    expect([Settings::$stepsOverride, Settings::$random, Settings::$seed, Settings::$walks, Settings::$writeReplays])
        ->toBe([null, false, null, Settings::DEFAULT_WALKS, true]);
});

it('puts the tests of a configured folder in the states group', function () {
    [$code, $output] = Support::pest(['--list-tests', '--group=states']);

    expect($code)->toBe(0)
        ->and($output)->toContain('CounterStatesTest')
        ->and($output)->not->toContain('ConfigurationTest');
});
