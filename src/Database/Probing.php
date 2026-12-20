<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Database\QueryException;

trait Probing
{
    public ?Closure $onBlocked = null;

    public ?Closure $onDeadlock = null;

    /**
     * @param  string  $query
     * @param  array<int|string, mixed>  $bindings
     */
    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        while (true) {
            $guarded = $this->onBlocked instanceof Closure && $this->guardsStatements();
            if ($guarded) {
                $this->getPdo()->exec('SAVEPOINT pest_states_probe');
            }

            try {
                $result = parent::runQueryCallback($query, $bindings, $callback);
                if ($guarded) {
                    $this->getPdo()->exec('RELEASE SAVEPOINT pest_states_probe');
                }

                return $result;
            } catch (QueryException $e) {
                if (LockErrors::deadlocked($e) && $this->onDeadlock instanceof Closure) {
                    ($this->onDeadlock)($e->getSql());

                    throw new Deadlock('The database found a deadlock: '.$e->getPrevious()?->getMessage(), previous: $e);
                }

                if (! $this->onBlocked instanceof Closure || ! LockErrors::timedOut($e)) {
                    throw $e;
                }

                if ($guarded) {
                    $this->getPdo()->exec('ROLLBACK TO SAVEPOINT pest_states_probe');
                }
                ($this->onBlocked)();
            }
        }
    }

    protected function guardsStatements(): bool
    {
        return false;
    }
}
