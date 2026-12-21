<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use LogicException;

final class UnfinishedChains
{
    private static ?LogicException $first = null;

    /**
     * @var list<Closure(): void>
     */
    private static array $deferred = [];

    public static function report(LogicException $error): void
    {
        self::$first ??= $error;
    }

    public static function defer(Closure $exploration): void
    {
        self::$deferred[] = $exploration;
    }

    public static function take(): ?LogicException
    {
        $error = self::$first;
        self::$first = null;

        return $error;
    }

    public static function explore(): void
    {
        $explorations = self::$deferred;
        self::$deferred = [];

        foreach ($explorations as $exploration) {
            $exploration();
        }
    }

    public static function discard(): void
    {
        self::$first = null;
        self::$deferred = [];
    }
}
