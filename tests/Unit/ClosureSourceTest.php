<?php

declare(strict_types=1);

use Eznix86\PestStates\Report\ClosureSource;
use Eznix86\PestStates\Tests\Fixtures\Closures\Forms;
use Eznix86\PestStates\Tests\Fixtures\Closures\Twin;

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

    expect(ClosureSource::of($body))->toBe(<<<'PHP'
        function (int $n) use (&$body): bool {
                return $n > 0 && true;
            }
        PHP)
        ->and(ClosureSource::of($static))->toBe('static fn (int $n): bool => $n > 1');
});

it('copies a multi-line arrow function up to the closing parenthesis of the call', function () {
    $call = fn (Closure $c) => $c;
    $closure = $call(fn (int $n) => $n > 1
        && $n < 5);

    expect(ClosureSource::of($closure))->toBe(<<<'PHP'
        fn (int $n) => $n > 1
                && $n < 5
        PHP);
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

it('says it does not know a closure that has no source file', function () {
    $evaluated = eval('return fn (int $n) => $n;');

    expect(ClosureSource::of(strlen(...)))->toBe('fn () => ...')
        ->and(ClosureSource::of($evaluated))->toBe('fn () => ...');
});

it('takes the closure of its own line and not an earlier line with the same parameters', function () {
    expect(ClosureSource::of(Forms::afterTwinOnPreviousLine()))->toBe("fn (\$x) => 'target'");
});

it('keeps every parameter when a default value has parentheses', function () {
    expect(ClosureSource::of(Forms::defaultsWithParentheses()))->toBe('fn (object $object = new SplFixedArray(2), int $count = 1) => $count');
});

it('ends an arrow function at the comma outside its brackets', function (string $name, string $expected) {
    expect(ClosureSource::of(Forms::arrowBodies()[$name]))->toBe($expected);
})->with([
    'array' => ['list', 'fn ($x) => [$x, 2]'],
    'call' => ['call', 'fn ($x) => max($x, 1)'],
    'match' => ['match', <<<'PHP'
        fn ($x) => match ($x) {
                        1, 2 => true, default => false
                    }
        PHP],
]);

it('ends a function at its own closing brace', function () {
    expect(ClosureSource::of(Forms::block()))->toBe(<<<'PHP'
        function ($n) {
                    if ($n) {
                        return 1;
                    }

                    return 2;
                }
        PHP)
        ->and(ClosureSource::of(Forms::blockWithUse()))->toBe(<<<'PHP'
        function ($a, $b) use ($c) {
                    return $a + $b + $c;
                }
        PHP);
});

it('ends a function after the closing brace of an earlier one on the same line', function () {
    expect(ClosureSource::of(Forms::afterAnotherBlock()))->toBe(<<<'PHP'
        function ($b) {
                    return $b;
                }
        PHP);
});

it('keeps static in front of a closure that follows a comma', function () {
    expect(ClosureSource::of(Forms::staticAfterComma()))->toBe('static fn ($s) => $s');
});

it('does not count closures of another line, another file or other parameters as twins', function () {
    [$first, $second] = Forms::sameParametersOnTwoLines();
    [$a, $b] = Forms::sameLineOtherParameters();
    $forms = Forms::sameLineInAnotherFile();
    $twin = Twin::sameLineInAnotherFile();

    expect(ClosureSource::of($second, [$first, $second]))->toBe("fn (\$n) => 'second'")
        ->and(ClosureSource::of($b, [$a, $b]))->toBe("fn (\$b) => 'b'")
        ->and(ClosureSource::of($twin, [$forms, $twin]))->toBe("fn (\$n) => 'twin'");
});
