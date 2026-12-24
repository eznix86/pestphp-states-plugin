<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Support;

function docsOutputRun(): string
{
    putenv('COLUMNS=120');
    [$code, $output] = Support::pest([Support::DOCS_OUTPUT]);
    putenv('COLUMNS');

    expect($code)->toBe(0);

    return implode("\n", array_map('rtrim', explode("\n", $output)));
}

it('prints the size of a complete exploration on the line of the passing test', function () {
    expect(docsOutputRun())->toMatch('/✓ it never ships an unpaid parcel 5 states · complete · \d\.\d\ds +\d\.\d\ds/');
});

it('prints the steps of a bounded exploration on the line of the passing test', function () {
    expect(docsOutputRun())->toMatch('/✓ it never ships an unpaid parcel within two steps 3 states · 2 steps \(bounded\) · \d\.\d\ds +\d\.\d\ds/');
});

it('lists the coverage notes of a passing test after the run', function () {
    expect(docsOutputRun())->toContain(<<<'TXT'

          Coverage notes:
          it never ships a parcel that was not listed
            ⚠ Calls never allowed, always refused: ship()
            ⚠ Fake outcomes never reached: PaymentGateway::charge → 'ok'
        TXT);
});
