<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Closure;
use PhpToken;
use ReflectionFunction;

final class ClosureSource
{
    /**
     * @param  list<Closure>  $registered
     */
    public static function of(Closure $closure, array $registered = []): string
    {
        $reflection = new ReflectionFunction($closure);
        $file = $reflection->getFileName();
        $lines = $file === false ? false : file($file);
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();

        if ($lines === false || $start === false || $end === false) {
            return 'fn () => ...';
        }

        $code = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        $tokens = array_values(PhpToken::tokenize('<?php '.$code));
        $parameters = array_map(fn (\ReflectionParameter $parameter): string => '$'.$parameter->getName(), $reflection->getParameters());

        $skip = self::twinsBefore($closure, $registered);

        foreach ($tokens as $index => $token) {
            if (! $token->is([T_FN, T_FUNCTION]) || self::parameterNames($tokens, $index) !== $parameters || $skip-- > 0) {
                continue;
            }

            $start = self::startOf($tokens, $index);
            $end = $token->is(T_FN) ? self::endOfArrow($tokens, $index) : self::endOfBlock($tokens, $index);

            return trim(implode('', array_map(fn (PhpToken $t): string => $t->text, array_slice($tokens, $start, $end - $start + 1))));
        }

        return 'fn () => ...';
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

        return json_encode([$reflection->getFileName(), $reflection->getStartLine(), array_map(fn (\ReflectionParameter $parameter): string => $parameter->getName(), $reflection->getParameters())], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<string>
     */
    private static function parameterNames(array $tokens, int $from): array
    {
        $names = [];
        $depth = 0;

        for ($i = $from + 1, $count = count($tokens); $i < $count; $i++) {
            $text = $tokens[$i]->text;

            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $tokens[$i]->is(T_VARIABLE)) {
                $names[] = $text;
            }
        }

        return $names;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function startOf(array $tokens, int $index): int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if ($tokens[$i]->is(T_WHITESPACE)) {
                continue;
            }

            return $tokens[$i]->is(T_STATIC) ? $i : $index;
        }

        return $index;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function endOfArrow(array $tokens, int $from): int
    {
        $depth = 0;
        $arrow = false;
        $last = $from;

        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            $text = $tokens[$i]->text;

            if ($arrow && $depth === 0 && in_array($text, [',', ')', ']', ';'], true)) {
                break;
            }

            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($text === '=>' && $depth === 0) {
                $arrow = true;
            }

            if (! $tokens[$i]->is(T_WHITESPACE)) {
                $last = $i;
            }
        }

        return $last;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function endOfBlock(array $tokens, int $from): int
    {
        $depth = 0;
        $count = count($tokens);

        for ($i = $from; $i < $count; $i++) {
            if ($tokens[$i]->text === '{') {
                $depth++;
            } elseif ($tokens[$i]->text === '}' && --$depth === 0) {
                return $i;
            }
        }

        return $count - 1;
    }
}
