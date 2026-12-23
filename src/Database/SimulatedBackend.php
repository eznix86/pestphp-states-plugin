<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Eznix86\PestStates\Result\QueryType;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\Grammar;
use LogicException;
use PDO;

final class SimulatedBackend implements Simulation
{
    private const string SAVEPOINT = 'pest_states_step';

    /**
     * @var list<array{seq: int, fiber: int, statement: Statement, committed: bool}>
     */
    private array $writes = [];

    /**
     * @var array<int, Delta>
     */
    private array $deltas = [];

    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $images = [];

    /**
     * @var list<Delta>
     */
    private array $hidden = [];

    private int $sequence = 0;

    private bool $viewing = false;

    private int $level = 0;

    private int $requests = 1;

    private ?Grammar $grammar = null;

    private ?PDO $pdo = null;

    private readonly Rows $rows;

    public function __construct(private readonly Connection $connection)
    {
        $this->rows = new Rows($connection);
    }

    public function start(Scheduler $scheduler, int $requests): void
    {
        Scheduler::attach($this->connection);

        $this->requests = $requests;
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

    public function execute(int $id, Statement $statement, bool $transactional, Closure $run): void
    {
        if ($statement->type === QueryType::Select) {
            $this->look($id, $run);

            return;
        }

        if (! $statement->type->writes()) {
            $this->refuseUntracked($statement);
            $run();

            return;
        }

        $write = ['seq' => $this->sequence++, 'fiber' => $id, 'statement' => $statement, 'committed' => ! $transactional];
        $this->writes[] = $write;
        $this->track($write, $run);
    }

    public function footprint(int $id, Statement $statement): Footprint
    {
        if (! $statement->reducible()) {
            return Footprint::unknown();
        }

        $open = [];

        foreach ($this->writes as $write) {
            if ($write['fiber'] !== $id || $write['committed']) {
                continue;
            }

            $access = $this->access($write['statement']);

            if (! $access instanceof Access) {
                return Footprint::unknown();
            }

            $open[] = $access;
        }

        $access = $this->access($statement);

        return $access instanceof Access ? new Footprint($access, $open, $statement->lock()) : Footprint::unknown();
    }

    public function commit(int $id): void
    {
        $this->executed();

        foreach ($this->writes as $index => $write) {
            if ($write['fiber'] === $id) {
                $this->writes[$index]['committed'] = true;
            }
        }
    }

    private function executed(): void
    {
        if ($this->viewing) {
            return;
        }

        $hidden = $this->hidden;
        $this->hidden = [];

        foreach ($hidden as $delta) {
            $this->rows->reapply($delta);
        }
    }

    public function committed(Closure $look): void
    {
        $this->hide(fn (array $write): bool => ! $write['committed']);
        $this->viewing = true;

        try {
            $look();
        } finally {
            $this->viewing = false;
            $this->executed();
        }
    }

    public function undo(int $id, int $mark): void
    {
        $this->executed();
        $kept = array_values(array_filter($this->writes, fn (array $write): bool => $write['fiber'] !== $id || $write['seq'] < $mark));

        if (count($kept) === count($this->writes)) {
            return;
        }

        $pdo = $this->connection->getPdo();
        $pdo->exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);

        $deltas = $this->deltas;
        $this->writes = $kept;
        $this->deltas = [];
        $this->images = [];

        foreach ($kept as $write) {
            $delta = $write['statement']->type === QueryType::Insert ? ($deltas[$write['seq']] ?? null) : null;

            $this->track($write, fn () => $delta instanceof Delta ? $this->rows->reapply($delta) : $this->rerun($write['statement']));
        }
    }

    public function abort(int $id, ?int $mark): void
    {
        if ($mark !== null) {
            $this->undo($id, $mark);
        }
    }

    public function level(int $id): int
    {
        return $this->connection->transactionLevel();
    }

    public function probes(): bool
    {
        return false;
    }

    public function finish(): void
    {
        $this->executed();

        if ($this->grammar instanceof Grammar) {
            $this->connection->setQueryGrammar($this->grammar);
        }

        $level = $this->level;

        Closure::bind(function () use ($level): void {
            $this->transactions = $level;
        }, $this->connection, Connection::class)();

        $this->pdo?->exec('RELEASE SAVEPOINT '.self::SAVEPOINT);
    }

    private function refuseUntracked(Statement $statement): void
    {
        if ($this->requests > 1 && $statement->writesUntracked()) {
            throw new LogicException(sprintf('The statement [%s] writes in a way the simulator cannot track, so it cannot hide a write that is not committed from the other requests. Use onConnection() to run this exploration on a real database.', mb_strimwidth($statement->sql, 0, 80, '...')));
        }
    }

    private function rerun(Statement $statement): void
    {
        $prepared = $this->connection->getPdo()->prepare($statement->sql);
        $this->connection->bindValues($prepared, $this->connection->prepareBindings($statement->bindings));
        $prepared->execute();
    }

    private function access(Statement $statement): ?Access
    {
        if (! $statement->reducible() || $statement->table === null) {
            return null;
        }

        $keys = $this->rows->primaryKey($statement->table);
        $keyed = count($keys) === 1 && $statement->keyedBy($keys[0]);

        return new Access($statement->table, $keyed ? $statement->rows : '*', $statement->type->writes());
    }

    /**
     * @param  Closure(): void  $run
     */
    private function look(int $id, Closure $run): void
    {
        $this->hide(fn (array $write): bool => $write['fiber'] !== $id && ! $write['committed']);

        try {
            $run();
        } finally {
            $this->executed();
        }
    }

    /**
     * @param  Closure(array{seq: int, fiber: int, statement: Statement, committed: bool}): bool  $hides
     */
    private function hide(Closure $hides): void
    {
        $hidden = array_filter($this->writes, fn (array $write): bool => $hides($write) && isset($this->deltas[$write['seq']]));

        $this->hidden = array_values(array_map(fn (array $write): Delta => $this->deltas[$write['seq']], $hidden));

        foreach (array_reverse($this->hidden) as $delta) {
            $this->rows->revert($delta);
        }
    }

    /**
     * @param  array{seq: int, fiber: int, statement: Statement, committed: bool}  $write
     * @param  Closure(): void  $run
     */
    private function track(array $write, Closure $run): void
    {
        $table = $write['statement']->table;

        if ($table === null) {
            $run();

            return;
        }

        $reason = $this->requests > 1 ? $this->rows->untrackable($table) : null;

        if ($reason !== null) {
            throw new LogicException(sprintf('The table [%s] %s, so the simulator cannot hide a write that is not committed from the other requests. Use onConnection() to run this exploration on a real database.', $table, $reason));
        }

        $before = $this->images[$table] ??= $this->rows->read($table);
        $run();

        if (array_any($this->writes, fn (array $kept): bool => $kept['seq'] === $write['seq'])) {
            $this->images[$table] = $this->rows->read($table);
            $this->deltas[$write['seq']] = $this->rows->diff($table, $before, $this->images[$table]);
        }
    }
}
