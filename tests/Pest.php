<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\LaravelTestCase;
use Eznix86\PestStates\Tests\Support;
use Orchestra\Testbench\TestCase;

states()->maxSteps(4)->in('States');

pest()->beforeEach(function (): void {
    Settings::$stepsOverride = null;
    Settings::$random = false;
    Settings::$seed = null;
    Settings::$walks = Settings::DEFAULT_WALKS;
    Settings::$writeReplays = false;
    Settings::$memoryLimit = null;
    Settings::$replayFolder = Support::freshReplayFolder();
})->afterEach(function (): void {
    Support::removeReplayFolder();
})->in('Feature', 'Unit', 'States', 'Laravel');

if (getenv('PEST_STATES_LARAVEL_REPLAYS') === '1' && getenv('PEST_STATES_REPLAYS') !== false && is_dir((string) getenv('PEST_STATES_REPLAYS')) && class_exists(TestCase::class)) {
    pest()->extend(LaravelTestCase::class)->in((string) getenv('PEST_STATES_REPLAYS'));
}

if (class_exists(TestCase::class)) {
    pest()->extend(LaravelTestCase::class)->in('Laravel', 'States/Self/CapturedQueueTest.php');
}
