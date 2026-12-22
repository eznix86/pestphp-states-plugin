<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

use Closure;
use DateTimeInterface;
use Mockery\LegacyMockInterface;
use ReflectionClass;
use ReflectionObject;
use UnitEnum;

final class Rebuilt
{
    public static function of(object $subject, Permutation $permutation): object
    {
        $seen = [];
        $value = self::value($subject, $permutation, $seen);

        return is_object($value) ? $value : $subject;
    }

    /**
     * @param  array<int, object>  $seen
     */
    private static function value(mixed $value, Permutation $permutation, array &$seen): mixed
    {
        if (is_array($value)) {
            $image = [];

            foreach ($value as $key => $item) {
                $image[$permutation->key($key)] = self::value($item, $permutation, $seen);
            }

            return $image;
        }

        if (! is_object($value)) {
            return $permutation->image($value);
        }

        if ($value instanceof Closure || $value instanceof UnitEnum || $value instanceof DateTimeInterface || $value instanceof LegacyMockInterface) {
            return $value;
        }

        return $seen[spl_object_id($value)] ?? self::object($value, $permutation, $seen);
    }

    /**
     * @param  array<int, object>  $seen
     */
    private static function object(object $value, Permutation $permutation, array &$seen): object
    {
        $copy = (new ReflectionClass($value))->newInstanceWithoutConstructor();
        $seen[spl_object_id($value)] = $copy;
        $done = [];

        for ($class = new ReflectionObject($value); $class instanceof ReflectionClass; $class = self::parent($class)) {
            foreach ($class->getProperties() as $property) {
                if (! $property->isStatic() && $property->isInitialized($value) && ! isset($done[$property->getDeclaringClass()->getName().'::'.$property->getName()])) {
                    $done[$property->getDeclaringClass()->getName().'::'.$property->getName()] = true;
                    $property->setValue($copy, self::value($property->getValue($value), $permutation, $seen));
                }
            }
        }

        return $copy;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return ReflectionClass<object>|null
     */
    private static function parent(ReflectionClass $class): ?ReflectionClass
    {
        $parent = $class->getParentClass();

        return $parent === false ? null : $parent;
    }
}
