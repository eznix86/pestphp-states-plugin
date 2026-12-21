<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;

it('does not walk unless --random is on', function () {
    expect(Settings::walks())->toBeNull();
});

it('walks the number of times asked, with the seed asked', function () {
    Settings::$random = true;
    Settings::$walks = 12;
    Settings::$seed = 5;

    $walks = Settings::walks();

    expect([$walks?->count, $walks?->seed])->toBe([12, 5]);
});

it('draws a seed when none is given and keeps it for the next walks', function () {
    Settings::$random = true;

    $first = Settings::walks();

    expect($first?->seed)->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(4294967295)
        ->and(Settings::$seed)->toBe($first?->seed)
        ->and(Settings::walks()?->seed)->toBe($first?->seed);
});

it('walks 1000 times unless --walks says otherwise', function () {
    Settings::$random = true;

    expect(Settings::walks()?->count)->toBe(1000);
});
