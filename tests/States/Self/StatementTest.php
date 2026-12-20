<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\Self\StatementForms;

it('reads the lock mode, the table and the rows of every SQL form, quoting and lock suffix', function () {
    expect(StatementForms::class)
        ->canReceive('parse')->with(
            ['select', 'update', 'delete'],
            ['"', '`'],
            ['items', 'app.items'],
            ['', ' for update', ' for no key update', ' for update skip locked', ' /*for update*/', ' for share', ' for key share', ' lock in share mode', ' /*for share*/'],
        )->atMost()->once()
        ->maxSteps(1)
        ->toNever(fn (StatementForms $forms) => $forms->misread());
});
