<?php

declare(strict_types=1);

use Eznix86\PestStates\Report\Export;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

enum Mode
{
    case Fast;
}

final class NeedsArguments extends RuntimeException
{
    public function __construct(string $first, int $second)
    {
        parent::__construct($first.$second);
    }
}

it('writes values as PHP that evaluates back to the same value', function (mixed $value) {
    expect(eval('return '.Export::value($value).';'))->toEqual($value);
})->with([
    'null' => [null],
    'bool' => [true],
    'int' => [-3],
    'float' => [1.0],
    'quoted string' => ["it's"],
    'list' => [[1, 'a', [2]]],
    'map' => [['key' => 1, 5 => 'x']],
    'enum' => [Mode::Fast],
    'object' => [new ArrayObject([1, 2])],
]);

it('writes a throwable as new, even when its constructor needs arguments', function () {
    expect(Export::value(new TimeoutException))->toBe('new \\'.TimeoutException::class)
        ->and(eval('return '.Export::value(new NeedsArguments('a', 1)).';'))->toBeInstanceOf(NeedsArguments::class);
});

it('refuses to write a closure', function () {
    expect(fn () => Export::value(fn () => 1))->toThrow(RuntimeException::class, 'closure');
});
