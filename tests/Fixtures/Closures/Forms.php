<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Closures;

use Closure;

final class Forms
{
    public static function sameLineInAnotherFile(): Closure
    {
        return fn ($n) => 'forms';
    }

    public static function afterTwinOnPreviousLine(): Closure
    {
        $before = fn ($x) => 'before';
        $target = fn ($x) => 'target';

        return $target;
    }

    public static function defaultsWithParentheses(): Closure
    {
        return fn (object $object = new SplFixedArray(2), int $count = 1) => $count;
    }

    /**
     * @return array<string, Closure>
     */
    public static function arrowBodies(): array
    {
        return [
            'list' => [fn ($x) => [$x, 2], 'tail'][0],
            'call' => [fn ($x) => max($x, 1), 'tail'][0],
            'match' => [fn ($x) => match ($x) {
                1, 2 => true, default => false
            }, 'tail'][0],
        ];
    }

    public static function block(): Closure
    {
        return [function ($n) {
            if ($n) {
                return 1;
            }

            return 2;
        }, 'tail'][0];
    }

    public static function afterAnotherBlock(): Closure
    {
        return [function ($a) {
            return $a;
        }, function ($b) {
            return $b;
        }][1];
    }

    public static function blockWithUse(): Closure
    {
        $c = 1;

        return [function ($a, $b) use ($c) {
            return $a + $b + $c;
        }, 'tail'][0];
    }

    public static function staticAfterComma(): Closure
    {
        return [1, static fn ($s) => $s][1];
    }

    public static function sameParametersOnTwoLines(): array
    {
        $first = fn ($n) => 'first';
        $second = fn ($n) => 'second';

        return [$first, $second];
    }

    public static function sameLineOtherParameters(): array
    {
        return [fn ($a) => 'a', fn ($b) => 'b'];
    }
}
