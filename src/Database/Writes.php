<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;

final class Writes
{
    /**
     * @var array<string, true>
     */
    private array $tables = [];

    private bool $listening = false;

    public function listen(Dispatcher $events): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;
        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $statement = Statement::parse($event->sql, []);

            if ($statement->type->writes() && $statement->table !== null) {
                $this->tables[$statement->table] = true;
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return array_keys($this->tables);
    }

    public function forget(): void
    {
        $this->tables = [];
    }
}
