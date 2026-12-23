<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;

final class Writes
{
    /**
     * @var array<string, true>
     */
    private array $tables = [];

    private bool $listening = false;

    public function __construct(
        private bool $recording,
    ) {}

    public function listen(Dispatcher $events): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true; // @pest-mutate-ignore: TrueToFalse
        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $statement = Statement::parse($event->sql, []);

            if ($this->recording && $statement->type->writes() && $statement->table !== null) {
                $this->tables[$statement->table] = true; // @pest-mutate-ignore: TrueToFalse
            }
        });
    }

    public function during(Closure $work): void
    {
        $before = $this->recording;
        $this->recording = true;

        try {
            $work();
        } finally {
            $this->recording = $before;
        }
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
