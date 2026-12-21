<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Throwable;

final class Clones
{
    public static function of(object $object): object
    {
        $copy = self::value($object);

        return is_object($copy) && $copy !== $object ? $copy : clone $object;
    }

    public static function value(mixed $value): mixed
    {
        try {
            return unserialize(serialize($value));
        } catch (Throwable) {
            return $value;
        }
    }
}
