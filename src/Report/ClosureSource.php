<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Closure;
use PhpToken;
use ReflectionFunction;
use ReflectionParameter;

final class ClosureSource
{
    private const string UNKNOWN = 'fn () => ...';

    /**
     * @param  list<Closure>  $registered
     */
    public static function of(Closure $closure, array $registered = []): string
    {
        $reflection = new ReflectionFunction($closure);
        $file = $reflection->getFileName();
        $lines = is_string($file) && is_file($file) ? file($file) : false;
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();

        if ($lines === false || $start === false || $end === false) {
            return self::UNKNOWN;
        }

        $tokens = PhpToken::tokenize('<?php '.implode('', array_slice($lines, $start - 1, $end - $start + 1)));
        $parameters = self::names($reflection);
        $skip = self::twinsBefore($closure, $registered);

        foreach ($tokens as $index => $token) {
            if (! $token->is([T_FN, T_FUNCTION]) || self::parameterNames($tokens, $index) !== $parameters || $skip-- > 0) {
                continue;
            }

            $first = self::startOf($tokens, $index);
            $last = $token->is(T_FN) ? self::endOfArrow($tokens, $index) : self::endOfBlock($tokens, $index);

            return implode('', array_slice($tokens, $first, $last - $first + 1));
        }

        return self::UNKNOWN;
    }

    /**
     * @param  list<Closure>  $registered
     */
    private static function twinsBefore(Closure $closure, array $registered): int
    {
        $twins = 0;
        $signature = self::signature($closure);

        foreach ($registered as $other) {
            if ($other === $closure) {
                break;
            }

            $twins += self::signature($other) === $signature ? 1 : 0;
        }

        return $twins;
    }

    private static function signature(Closure $closure): string
    {
        $reflection = new ReflectionFunction($closure);

        return json_encode([$reflection->getFileName(), $reflection->getStartLine(), self::names($reflection)], JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private static function names(ReflectionFunction $reflection): array
    {
        return array_map(fn (ReflectionParameter $parameter): string => '$'.$parameter->getName(), $reflection->getParameters());
    }

    /**
     * @param  array<PhpToken>  $tokens
     * @return list<string>
     */
    private static function parameterNames(array $tokens, int $from): array
    {
        $names = [];
        $depth = 0;

        foreach (array_slice($tokens, $from) as $token) {
            if ($token->text === '(') {
                $depth++;
            } elseif ($token->text === ')') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $token->is(T_VARIABLE)) {
                $names[] = $token->text;
            }
        }

        return $names;
    }

    /**
     * @param  array<PhpToken>  $tokens
     */
    private static function startOf(array $tokens, int $index): int
    {
        foreach (array_reverse(array_slice($tokens, 0, $index), true) as $i => $token) {
            if ($token->is(T_WHITESPACE)) {
                continue;
            }

            return $token->is(T_STATIC) ? $i : $index;
        }

        return $index;
    }

    /**
     * @param  array<PhpToken>  $tokens
     */
    private static function endOfArrow(array $tokens, int $from): int
    {
        $depth = 0;
        $last = $from;

        foreach (array_slice($tokens, $from, null, true) as $i => $token) {
            if ($depth === 0 && in_array($token->text, [',', ')', ']', ';'], true)) {
                break;
            }

            if (in_array($token->text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                $depth--;
            }

            if (! $token->is(T_WHITESPACE)) {
                $last = $i;
            }
        }

        return $last;
    }

    /**
     * @param  array<PhpToken>  $tokens
     */
    private static function endOfBlock(array $tokens, int $from): int
    {
        $depth = 0;
        $end = $from;

        foreach (array_slice($tokens, $from, null, true) as $i => $token) {
            $end = $i;

            if ($token->text === '{') {
                $depth++;
            } elseif ($token->text === '}' && --$depth === 0) {
                break;
            }
        }

        return $end;
    }
}
