<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\LaravelTestCase;
use Eznix86\PestStates\Tests\Support;
use Orchestra\Testbench\TestCase;

states()->maxSteps(4)->in('States');

pest()->beforeEach(function (): void {
    Support::isolate();
})->in('Feature', 'Unit', 'States', 'Laravel');

if (class_exists(TestCase::class)) {
    pest()->extend(LaravelTestCase::class)->in('Laravel', 'States/Self/CapturedQueueTest.php', 'Fixtures/Suites/DocsOutput.php');
}
