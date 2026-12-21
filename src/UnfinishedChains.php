<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use LogicException;

final class UnfinishedChains
{
    private static ?LogicException $first = null;

    public static function report(LogicException $error): void
    {
        self::$first ??= $error;
    }

    public static function take(): ?LogicException
    {
        $error = self::$first;
        self::$first = null;

        return $error;
    }
}
