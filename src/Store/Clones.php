<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use LogicException;
use Mockery\MockInterface;
use ReflectionClass;
use SplObjectStorage;
use Throwable;
use UnitEnum;

final class Clones
{
    public static function of(object $object): object
    {
        $copy = self::value($object);

        return is_object($copy) && $copy !== $object ? $copy : clone $object;
    }

    public static function deep(object $object): object
    {
        try {
            $copy = unserialize(serialize($object));

            if (is_object($copy)) {
                return $copy;
            }
        } catch (Throwable) {
        }

        /** @var SplObjectStorage<object, object> $seen */
        $seen = new SplObjectStorage;
        $copy = self::walk($object, $seen, true);

        return is_object($copy) ? $copy : throw new LogicException(sprintf('[%s] cannot be copied for the state before a step.', $object::class));
    }

    public static function value(mixed $value): mixed
    {
        try {
            return unserialize(serialize($value));
        } catch (Throwable) {
            return $value;
        }
    }

    /**
     * @param  SplObjectStorage<object, object>  $seen
     */
    private static function walk(mixed $value, SplObjectStorage $seen, bool $top = false): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => self::walk($item, $seen), $value);
        }

        if (! is_object($value) || $value instanceof Closure || $value instanceof UnitEnum || ($value instanceof MockInterface && ! $top)) {
            return $value;
        }

        if (isset($seen[$value])) {
            return $seen[$value];
        }

        $class = new ReflectionClass($value);
        $cloned = $class->isInternal() || $value instanceof MockInterface;

        try {
            $copy = $cloned ? clone $value : $class->newInstanceWithoutConstructor();
        } catch (Throwable $e) {
            throw new LogicException(sprintf('The state before a step needs a copy of [%s], and it cannot be copied: %s', $value::class, $e->getMessage()), 0, $e);
        }

        $seen[$value] = $copy;

        if ($class->isInternal()) {
            return $copy;
        }

        for ($level = $class; $level !== false; $level = $level->getParentClass()) {
            foreach ($level->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $level->getName() || $property->isStatic() || $property->isVirtual() || ! $property->isInitialized($value)) {
                    continue;
                }

                $copied = self::walk($property->getValue($value), $seen);

                if (! $property->isReadOnly()) {
                    $property->setValue($copy, $copied);
                } elseif (! $cloned) {
                    Closure::bind(fn () => $property->setValue($copy, $copied), $copy, $level->getName())();
                }
            }
        }

        return $copy;
    }
}
