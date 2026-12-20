<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\Grammar;
use PDO;

final class SimulatedBackend implements Backend
{
    private const string SAVEPOINT = 'pest_states_step';

    /**
     * @var list<array{seq: int, fiber: int, statement: Statement}>
     */
    private array $writes = [];

    private int $sequence = 0;

    private int $level = 0;

    private ?Grammar $grammar = null;

    private ?PDO $pdo = null;

    public function __construct(private readonly Connection $connection) {}

    public function start(Scheduler $scheduler, int $requests): void
    {
        Scheduler::attach($this->connection, true);

        $this->level = $this->connection->transactionLevel();
        $this->grammar = $this->connection->getQueryGrammar();
        $this->pdo = $this->connection->getPdo();

        $this->connection->setQueryGrammar(Grammars::simulating($this->connection));
        $this->pdo->exec('SAVEPOINT '.self::SAVEPOINT);
    }

    public function enter(int $id): void {}

    public function owns(Connection $connection): bool
    {
        return $connection === $this->connection;
    }

    public function mark(): int
    {
        return $this->sequence;
    }

    public function record(int $id, Statement $statement): void
    {
        if ($statement->type->writes()) {
            $this->writes[] = ['seq' => $this->sequence++, 'fiber' => $id, 'statement' => $statement];
        }
    }

    public function undo(int $id, int $mark): void
    {
        $kept = array_values(array_filter($this->writes, fn (array $write): bool => $write['fiber'] !== $id || $write['seq'] < $mark));

        if (count($kept) === count($this->writes)) {
            return;
        }

        $pdo = $this->connection->getPdo();
        $pdo->exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);

        foreach ($kept as $write) {
            $statement = $pdo->prepare($write['statement']->sql);
            $this->connection->bindValues($statement, $this->connection->prepareBindings($write['statement']->bindings));
            $statement->execute();
        }

        $this->writes = $kept;
    }

    public function abort(int $id, ?int $mark): void
    {
        if ($mark !== null) {
            $this->undo($id, $mark);
        }
    }

    public function probes(): bool
    {
        return false;
    }

    public function finish(): void
    {
        if ($this->grammar instanceof Grammar) {
            $this->connection->setQueryGrammar($this->grammar);
        }

        $level = $this->level;

        Closure::bind(function () use ($level): void {
            $this->transactions = $level;
        }, $this->connection, Connection::class)();

        $this->pdo?->exec('RELEASE SAVEPOINT '.self::SAVEPOINT);
    }
}
