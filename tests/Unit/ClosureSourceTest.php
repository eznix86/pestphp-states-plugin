<?php

declare(strict_types=1);

use Eznix86\PestStates\Report\ClosureSource;

it('copies an arrow function out of a line that holds other code', function () {
    $closure = fn (int $a, int $b) => $a + $b > 3;
    $other = [fn (string $x) => $x, $closure, 'tail'];

    expect(ClosureSource::of($other[1]))->toBe('fn (int $a, int $b) => $a + $b > 3');
});

it('picks the closure whose parameters match when two sit on one line', function () {
    [$first, $second] = [fn ($one) => $one, fn ($two, $three) => [$two, $three]];

    expect(ClosureSource::of($second))->toBe('fn ($two, $three) => [$two, $three]')
        ->and(ClosureSource::of($first))->toBe('fn ($one) => $one');
});

it('copies a closure with a body and a static arrow function', function () {
    $body = function (int $n) use (&$body): bool {
        return $n > 0 && true;
    };
    $static = static fn (int $n): bool => $n > 1;

    expect(ClosureSource::of($body))->toBe("function (int \$n) use (&\$body): bool {\n        return \$n > 0 && true;\n    }")
        ->and(ClosureSource::of($static))->toBe('static fn (int $n): bool => $n > 1');
});

it('copies a multi-line arrow function up to the closing parenthesis of the call', function () {
    $call = fn (Closure $c) => $c;
    $closure = $call(fn (int $n) => $n > 1
        && $n < 5);

    expect(ClosureSource::of($closure))->toBe("fn (int \$n) => \$n > 1\n        && \$n < 5");
});

it('tells apart two closures with the same parameters on one line by the order they were registered', function () {
    [$first, $second] = [fn (int $n) => $n > 1, fn (int $n) => $n < 5];

    expect(ClosureSource::of($first, [$first, $second]))->toBe('fn (int $n) => $n > 1')
        ->and(ClosureSource::of($second, [$first, $second]))->toBe('fn (int $n) => $n < 5')
        ->and(ClosureSource::of($second, [$second, $first]))->toBe('fn (int $n) => $n > 1');
});

it('counts only the closures of the same line and parameters before it', function () {
    $other = fn (string $s) => $s;
    [$first, $second] = [fn (int $n) => $n > 1, fn (int $n) => $n < 5];

    expect(ClosureSource::of($second, [$other, $first, $second]))->toBe('fn (int $n) => $n < 5');
});
