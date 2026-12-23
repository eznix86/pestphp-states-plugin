<?php

declare(strict_types=1);

use Eznix86\PestStates\Folders;

it('lets a test turn strictness off inside a strict folder', function () {
    $folders = new Folders;
    $folders->markStrict('/virtual/strict');

    expect($folders->strict('/virtual/strict/ATest.php', false))->toBeFalse()
        ->and($folders->strict('/virtual/strict/ATest.php', true))->toBeTrue()
        ->and($folders->strict('/virtual/strict/ATest.php', null))->toBeTrue();
});

it('is not strict outside every strict folder', function () {
    $folders = new Folders;
    $folders->markStrict('/virtual/strict');

    expect($folders->strict('/virtual/other/ATest.php', null))->toBeFalse();
});

it('keeps the state limit of a folder when another folder only sets the step limit', function () {
    $folders = new Folders;
    $folders->add('/virtual/a', 3, 9);
    $folders->add('/virtual/b', 4);

    expect($folders->maxStates('/virtual/a/ATest.php', null))->toBe(9)
        ->and($folders->maxStates('/virtual/b/ATest.php', null))->toBe(100000)
        ->and($folders->maxSteps('/virtual/b/ATest.php', null))->toBe(4);
});

it('picks the deepest folder for the step limit', function () {
    $folders = new Folders;
    $folders->add('/virtual/deep', 7);
    $folders->add('/virtual', 3);

    expect($folders->maxSteps('/virtual/deep/ATest.php', null))->toBe(7)
        ->and($folders->maxSteps('/virtual/ATest.php', null))->toBe(3);
});
