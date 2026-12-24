<?php

declare(strict_types=1);

function phpstanErrors(string $file): int
{
    $directory = dirname(__DIR__).'/Fixtures/Types';
    $output = shell_exec(sprintf(
        '%s analyse --no-progress --error-format=json -c %s %s 2>/dev/null',
        escapeshellarg(dirname(__DIR__, 2).'/vendor/bin/phpstan'),
        escapeshellarg($directory.'/phpstan.neon'),
        escapeshellarg($directory.'/'.$file),
    ));
    $report = json_decode((string) $output, true, flags: JSON_THROW_ON_ERROR);

    return $report['totals']['file_errors'];
}

it('gives phpstan the model class that row() and rows() return', function () {
    expect(phpstanErrors('Typed.php'))->toBe(0);
});

it('lets phpstan reject a row of another model class', function () {
    expect(phpstanErrors('Untyped.php'))->toBe(1);
});
