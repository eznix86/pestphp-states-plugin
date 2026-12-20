<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Closure;
use RuntimeException;
use Throwable;
use UnitEnum;

final class Export
{
    public static function value(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value), is_int($value), is_float($value), is_string($value) => var_export($value, true),
            is_array($value) => self::array($value),
            $value instanceof UnitEnum => '\\'.$value::class.'::'.$value->name,
            $value instanceof Throwable => self::throwable($value),
            $value instanceof Closure => throw new RuntimeException('A closure cannot be written into a replay file.'),
            is_object($value) => 'unserialize('.var_export(serialize($value), true).')',
            default => throw new RuntimeException('This value cannot be written into a replay file.'),
        };
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public static function array(array $values): string
    {
        $parts = [];

        foreach ($values as $key => $item) {
            $parts[] = (array_is_list($values) ? '' : var_export($key, true).' => ').self::value($item);
        }

        return '['.implode(', ', $parts).']';
    }

    private static function throwable(Throwable $e): string
    {
        $constructor = (new \ReflectionClass($e))->getConstructor();

        if (! $constructor instanceof \ReflectionMethod || $constructor->getNumberOfRequiredParameters() === 0) {
            return 'new \\'.$e::class;
        }

        return '(new \ReflectionClass(\\'.$e::class.'::class))->newInstanceWithoutConstructor()';
    }
}
