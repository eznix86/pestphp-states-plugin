<?php

declare(strict_types=1);

use Eznix86\PestStates\Folders;

it('ignores a trailing slash on a folder', function () {
    $folders = new Folders;
    $folders->add('/virtual/states/', 3, 9);
    $folders->markStrict('/virtual/strict/');

    expect($folders->maxSteps('/virtual/states/ATest.php', null))->toBe(3)
        ->and($folders->maxStates('/virtual/states/ATest.php', null))->toBe(9)
        ->and($folders->strict('/virtual/strict/ATest.php', null))->toBeTrue();
});

it('lets the test override the folder limits', function () {
    $folders = new Folders;
    $folders->add('/virtual/states', 3, 9);

    expect($folders->maxSteps('/virtual/states/ATest.php', 5))->toBe(5)
        ->and($folders->maxStates('/virtual/states/ATest.php', 20))->toBe(20);
});

it('uses the defaults outside a folder, and for a folder with no state limit', function () {
    $folders = new Folders;
    $folders->add('/virtual/steps', 3);

    expect($folders->maxSteps('/elsewhere/ATest.php', null))->toBe(6)
        ->and($folders->maxStates('/virtual/steps/ATest.php', null))->toBe(100000);
});

it('picks the deepest folder for the state limit too', function () {
    $folders = new Folders;
    $folders->add('/virtual', 3, 10);
    $folders->add('/virtual/deep', 3, 20);

    expect($folders->maxStates('/virtual/deep/ATest.php', null))->toBe(20)
        ->and($folders->maxStates('/virtual/ATest.php', null))->toBe(10);
});

it('does not match a folder that only shares a prefix', function () {
    $folders = new Folders;
    $folders->markStrict('/virtual/strict');

    expect($folders->strict('/virtual/strictly/ATest.php', null))->toBeFalse();
});
