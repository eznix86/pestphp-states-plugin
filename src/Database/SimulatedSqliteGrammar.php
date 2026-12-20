<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

final class SimulatedSqliteGrammar extends SQLiteGrammar
{
    use Simulated;

    // SQLite compiles lockForUpdate() and sharedLock() to an empty string.
    protected function compileLock(Builder $query, $value): string
    {
        return match (true) {
            is_string($value) => ' /*'.$value.'*/',
            $value === true => ' /*for update*/',
            default => ' /*for share*/',
        };
    }
}
