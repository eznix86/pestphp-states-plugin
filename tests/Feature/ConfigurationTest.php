<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Support;

it('defaults to 6 steps outside configured folders', function () {
    expect(Settings::maxSteps('/nowhere/OtherTest.php', null))->toBe(6);
});

it('picks the deepest configured folder for a test file', function () {
    Settings::folder('/virtual/states', 3);
    Settings::folder('/virtual/states/deep', 9);

    expect(Settings::maxSteps('/virtual/states/ATest.php', null))->toBe(3)
        ->and(Settings::maxSteps('/virtual/states/deep/BTest.php', null))->toBe(9)
        ->and(Settings::maxSteps('/virtual/states-other/CTest.php', null))->toBe(6);
});

it('lets the test and then the command line override the folder', function () {
    Settings::folder('/virtual/states', 3);

    expect(Settings::maxSteps('/virtual/states/ATest.php', 8))->toBe(8);

    Settings::$stepsOverride = 2;

    expect(Settings::maxSteps('/virtual/states/ATest.php', 8))->toBe(2);
});

it('puts the tests of a configured folder in the states group', function () {
    [$code, $output] = Support::pest(['--list-tests', '--group=states']);

    expect($code)->toBe(0)
        ->and($output)->toContain('CounterStatesTest')
        ->and($output)->not->toContain('ConfigurationTest');
});
