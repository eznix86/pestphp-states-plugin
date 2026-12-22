<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Alike\Room;

it('refuses alike next to a Laravel app', function () {
    expect(fn () => expect(Room::class)
        ->canReceive('switchOn')->with(['lamp1', 'lamp2'])->alike()
        ->toNever(fn () => false))->toThrow(LogicException::class, 'alike() does not work with a Laravel app yet.');
});
