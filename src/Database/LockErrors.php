<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use PDOException;
use Throwable;

final class LockErrors
{
    public static function timedOut(Throwable $e): bool
    {
        [$state, $code] = self::info($e);

        return $code === 1205 || $state === '55P03';
    }

    public static function deadlocked(Throwable $e): bool
    {
        [$state, $code] = self::info($e);

        return $code === 1213 || $state === '40P01';
    }

    /**
     * @return array{string|null, int|null}
     */
    private static function info(Throwable $e): array
    {
        $pdo = $e instanceof PDOException ? $e : $e->getPrevious();
        $info = $pdo instanceof PDOException ? $pdo->errorInfo : null;
        $state = is_array($info) && is_string($info[0] ?? null) ? $info[0] : null;
        $code = is_array($info) && is_int($info[1] ?? null) ? $info[1] : null;

        return [$state, $code];
    }
}
