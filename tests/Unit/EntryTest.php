<?php

declare(strict_types=1);

use Eznix86\PestStates\Support\Entry;

const ENTRY = ['name' => 'it counts', 'states' => 3, 'steps' => 4, 'seconds' => 0.5, 'complete' => false, 'seed' => 7, 'notes' => ['a note']];

it('writes every field of an entry and reads it back', function () {
    $entry = Entry::fromArray(ENTRY);

    expect($entry)->toEqual(new Entry('it counts', 3, 4, 0.5, false, 7, ['a note']))
        ->and($entry?->toArray())->toBe(ENTRY);
});

it('reads an entry without a seed as unseeded', function () {
    expect(Entry::fromArray(array_diff_key(ENTRY, ['seed' => 0]))?->seed)->toBeNull();
});

it('keeps only the notes that are text', function () {
    expect(Entry::fromArray([...ENTRY, 'notes' => ['a', 1, null, 'b']])?->notes)->toBe(['a', 'b']);
});

it('refuses what is not a well formed entry', function (mixed $data) {
    expect(Entry::fromArray($data))->toBeNull();
})->with([
    'not an array' => ['it counts'],
    'name is a number' => [[...ENTRY, 'name' => 1]],
    'name is missing' => [array_diff_key(ENTRY, ['name' => 0])],
    'states is text' => [[...ENTRY, 'states' => '3']],
    'steps is missing' => [array_diff_key(ENTRY, ['steps' => 0])],
    'seconds is a whole number' => [[...ENTRY, 'seconds' => 1]],
    'complete is a number' => [[...ENTRY, 'complete' => 1]],
    'seed is text' => [[...ENTRY, 'seed' => '7']],
    'notes is text' => [[...ENTRY, 'notes' => 'a note']],
    'notes is missing' => [array_diff_key(ENTRY, ['notes' => 0])],
]);
