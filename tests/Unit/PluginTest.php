<?php

declare(strict_types=1);

use Eznix86\PestStates\Plugin;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Support;
use Symfony\Component\Console\Output\BufferedOutput;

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
    [$code, $output] = Support::pest([Support::PASSING_RULES]);

    expect($code)->toBe(0)
        ->and($output)->toMatch('/✓ it counts\s+2 states · complete · \d+\.\d\ds/')
        ->and($output)->not->toContain('States explored');
});

it('prints one line per exploration after the run in compact mode', function () {
    [$code, $output] = Support::pest([Support::PASSING_RULES, '--compact']);

    expect($code)->toBe(0)
        ->and($output)->toContain('States explored:')
        ->and($output)->toMatch('/it keeps three rules in one exploration  2 states · complete · \d+\.\d\ds/')
        ->and($output)->toMatch('/it counts  2 states · complete · \d+\.\d\ds/');
});

it('merges the lines of all workers after the run with --parallel and leaves no file behind', function () {
    $temp = Support::replayFolder().'/tmp';
    mkdir($temp);

    [$code, $output] = Support::pest([Support::PASSING_RULES, '--parallel', '--processes=2'], temp: $temp);

    expect($code)->toBe(0)
        ->and($output)->toContain('States explored:')
        ->and($output)->toMatch('/it keeps three rules in one exploration  2 states · complete · \d+\.\d\ds/')
        ->and($output)->toMatch('/it counts  2 states · complete · \d+\.\d\ds/')
        ->and(glob($temp.'/pest-states-*') ?: [])->toBe([]);
});

it('leaves the line of a failing test as it was, and fails the run', function () {
    [$code, $output] = Support::pest([Support::BROKEN_RULE]);

    expect($code)->toBeGreaterThan(0)
        ->and($output)->toContain('⨯ it never counts to two')
        ->and($output)->not->toMatch('/⨯ it never counts to two\s+\d+ states/');
});

it('stops the search at the depth given with --steps in a real run', function () {
    [$code] = Support::pest([Support::BROKEN_RULE, '--steps=1']);

    expect($code)->toBe(0);
});

it('writes a replay file by default in a real run', function () {
    $replay = Support::replayFolder().'/BrokenRuleNeverCountsToTwoTest.php';

    Support::pest([Support::BROKEN_RULE], replays: true);

    expect($replay)->toBeFile();
});

it('reads the replay folder from PEST_STATES_REPLAYS', function () {
    Settings::folders()->replay = null;
    putenv('PEST_STATES_REPLAYS=/somewhere/replays/');

    try {
        expect(Settings::folders()->replayFolder())->toBe('/somewhere/replays');
        Settings::folders()->replay = '/set/in/code';
        expect(Settings::folders()->replayFolder())->toBe('/set/in/code');
    } finally {
        putenv('PEST_STATES_REPLAYS');
    }
});

it('sets the replay folder with states()->replaysIn, relative to the file that calls it', function () {
    Settings::folders()->replay = null;

    states()->replaysIn('/absolute/replays/');
    expect(Settings::folders()->replayFolder())->toBe('/absolute/replays');

    states()->replaysIn('out');
    expect(Settings::folders()->replayFolder())->toBe(__DIR__.'/out');
});
