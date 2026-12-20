<?php

declare(strict_types=1);

use Eznix86\PestStates\Plugin;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Support;
use Symfony\Component\Console\Output\BufferedOutput;

const BROKEN = 'tests/Fixtures/Suites/BrokenRule.php';
const PASSING = 'tests/Fixtures/Suites/PassingRules.php';

it('removes --steps and --no-replays before PHPUnit sees them', function () {
    $plugin = new Plugin(new BufferedOutput);

    expect($plugin->handleArguments(['pest', '--steps=9', 'tests', '--no-replays']))->toBe(['pest', 'tests'])
        ->and(Settings::$stepsOverride)->toBe(9)
        ->and(Settings::$writeReplays)->toBeFalse();
});

it('accepts --steps with a separate value', function () {
    $plugin = new Plugin(new BufferedOutput);

    expect($plugin->handleArguments(['pest', '--steps', '3', 'tests']))->toBe(['pest', 'tests'])
        ->and(Settings::$stepsOverride)->toBe(3);
});

it('leaves the settings alone when no flag is given', function () {
    $plugin = new Plugin(new BufferedOutput);

    expect($plugin->handleArguments(['pest', '--filter=x']))->toBe(['pest', '--filter=x'])
        ->and(Settings::$stepsOverride)->toBeNull();
});

it('puts the states, steps and seconds on the line of the test that passed', function () {
    [$code, $output] = Support::pest([PASSING]);

    expect($code)->toBe(0)
        ->and($output)->toMatch('/✓ it counts\s+2 states · complete · \d+\.\d\ds/')
        ->and($output)->not->toContain('States explored');
});

it('prints one line per exploration after the run in compact mode', function () {
    [$code, $output] = Support::pest([PASSING, '--compact']);

    expect($code)->toBe(0)
        ->and($output)->toContain('States explored:')
        ->and($output)->toMatch('/it keeps three rules in one exploration  2 states · complete · \d+\.\d\ds/')
        ->and($output)->toMatch('/it counts  2 states · complete · \d+\.\d\ds/');
});

it('merges the lines of all workers after the run with --parallel and leaves no file behind', function () {
    $temp = Support::replayFolder().'/tmp';
    mkdir($temp);

    [$code, $output] = Support::pest([PASSING, '--parallel', '--processes=2'], temp: $temp);

    expect($code)->toBe(0)
        ->and($output)->toContain('States explored:')
        ->and($output)->toMatch('/it keeps three rules in one exploration  2 states · complete · \d+\.\d\ds/')
        ->and($output)->toMatch('/it counts  2 states · complete · \d+\.\d\ds/')
        ->and(glob($temp.'/pest-states-*') ?: [])->toBe([]);
});

it('leaves the line of a failing test as it was', function () {
    [, $output] = Support::pest([BROKEN]);

    expect($output)->toContain('⨯ it never counts to two')
        ->and($output)->not->toMatch('/⨯ it never counts to two\s+\d+ states/');
});

it('deepens the search with --steps in a real run', function () {
    [$shallow] = Support::pest([BROKEN, '--steps=1']);
    [$default] = Support::pest([BROKEN]);

    expect($shallow)->toBe(0)->and($default)->toBeGreaterThan(0);
});

it('writes a replay file by default and not with --no-replays', function () {
    $folder = Support::replayFolder();
    $replay = $folder.'/BrokenRuleNeverCountsToTwoTest.php';

    Support::pest([BROKEN, '--no-replays']);
    $without = file_exists($replay);

    Support::pest([BROKEN], replays: true);

    expect($without)->toBeFalse()->and($replay)->toBeFile();
});

it('reads the replay folder from PEST_STATES_REPLAYS', function () {
    Settings::$replayFolder = null;
    putenv('PEST_STATES_REPLAYS=/somewhere/replays/');

    try {
        expect(Settings::replayFolder())->toBe('/somewhere/replays');
        Settings::$replayFolder = '/set/in/code';
        expect(Settings::replayFolder())->toBe('/set/in/code');
    } finally {
        putenv('PEST_STATES_REPLAYS');
    }
});

it('sets the replay folder with states()->replaysIn, relative to the file that calls it', function () {
    Settings::$replayFolder = null;

    states()->replaysIn('/absolute/replays/');
    expect(Settings::replayFolder())->toBe('/absolute/replays');

    states()->replaysIn('out');
    expect(Settings::replayFolder())->toBe(__DIR__.'/out');
});
