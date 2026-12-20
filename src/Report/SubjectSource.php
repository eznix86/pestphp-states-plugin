<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use PhpToken;
use RuntimeException;

final class SubjectSource
{
    public static function of(string $file, int $line): string
    {
        $code = file_get_contents($file);

        if ($code === false) {
            throw new RuntimeException('The test file cannot be read.');
        }

        $tokens = array_values(PhpToken::tokenize($code));
        $open = null;

        foreach ($tokens as $index => $token) {
            if ($token->line > $line) {
                break;
            }

            if ($token->is(T_STRING) && strtolower($token->text) === 'expect' && self::next($tokens, $index) !== null) {
                $open = self::next($tokens, $index);
            }
        }

        if ($open === null) {
            throw new RuntimeException('The expect() call was not found.');
        }

        $depth = 0;
        $text = '';

        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += $tokens[$i]->text === '(' ? 1 : ($tokens[$i]->text === ')' ? -1 : 0);

            if ($tokens[$i]->is(T_VARIABLE)) {
                throw new RuntimeException('The subject uses a variable, so it cannot be written into a replay file.');
            }

            if ($depth === 0) {
                return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\s*\n\s*(->|\?->)/', '$1', $text)));
            }

            $text .= $i === $open ? '' : $tokens[$i]->text;
        }

        throw new RuntimeException('The expect() call is not closed.');
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function next(array $tokens, int $index): ?int
    {
        for ($i = $index + 1, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i]->is(T_WHITESPACE)) {
                continue;
            }

            return $tokens[$i]->text === '(' ? $i : null;
        }

        return null;
    }
}
