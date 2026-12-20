<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

final class Name
{
    public static function short(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
