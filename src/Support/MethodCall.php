<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

use BadMethodCallException;

final class MethodCall
{
    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public static function invoke(object $target, string $method, array $arguments): mixed
    {
        $callable = [$target, $method];

        if (! is_callable($callable)) {
            throw new BadMethodCallException(sprintf('Call to undefined method %s::%s().', $target::class, $method));
        }

        return $callable(...$arguments);
    }
}
