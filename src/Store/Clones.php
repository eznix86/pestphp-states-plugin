<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Throwable;

final class Clones
{
    public static function of(object $object): object
    {
        try {
            $copy = unserialize(serialize($object));
        } catch (Throwable) {
            return clone $object;
        }

        return is_object($copy) ? $copy : clone $object;
    }
}
