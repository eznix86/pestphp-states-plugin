<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Backend;
use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Database\Isolation;
use Eznix86\PestStates\Database\Pruned;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Database\SimulatedBackend;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Store\Scope;
use Eznix86\PestStates\Store\SharedState;
use Eznix86\PestStates\Tests\Fixtures\Registry;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedBackend;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedIsolation;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedRun;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedSimulation;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;

function schedulingConnection(string $driver = 'sqlite'): Connection
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('create table items (id integer primary key, v text)');
    $connection = new Connection($pdo, '', '', ['driver' => $driver]);
    $connection->setEventDispatcher(new Dispatcher);

    return $connection;
}

/**
 * @param  list<Closure(): mixed>  $requests
 * @return array{array<int, Throwable>, Step}
 */
function schedule(array $requests, Backend $backend, ?ScriptedRun $run = null, ?Isolation $isolation = null, bool $mayCrash = false, ?Closure $atCommit = null, ?stdClass $handle = null, ?Connection $on = null): array
{
    $connection = $on ?? ($backend instanceof ScriptedBackend || $backend instanceof ScriptedSimulation ? $backend->connection : throw new LogicException('Scripted backends only.'));
    $step = new Step('act', []);
    $scheduler = new Scheduler($connection, $run ?? new ScriptedRun, $step, $mayCrash, $backend, $isolation ?? new ScriptedIsolation, $atCommit);
    $handle ??= new stdClass;
    $handle->scheduler = $scheduler;
    $failures = $scheduler->run($requests);

    return [$failures, $step];
}

function stallingOnce(Connection $connection, stdClass $handle, string $containing): void
{
    $stalls = 1;
    Scheduler::attach($connection);
    $connection->beforeExecuting(function (string $sql) use (&$stalls, $handle, $containing): void {
        if ($stalls > 0 && str_contains($sql, $containing)) {
            $stalls--;
            $handle->scheduler->stall();
        }
    });
}

function holding(Connection $connection, int $row, bool $thenSelect = false): Closure
{
    return function () use ($connection, $row, $thenSelect): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [$row]);

        if ($thenSelect) {
            $connection->select('select 1');
        }
    };
}

function simulatedConnection(): SQLiteConnection
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('create table items (id integer primary key, v text)');
    $pdo->exec('create table pairs (a integer, b integer, primary key (a, b))');
    $connection = new SQLiteConnection($pdo);
    $connection->setEventDispatcher(new Dispatcher);

    return $connection;
}

/**
 * @return list<string>
 */
function storedItems(Connection $connection): array
{
    return array_map(fn (object $row): string => $row->id.':'.$row->v, $connection->getPdo()->query('select id, v from items order by id')->fetchAll(PDO::FETCH_OBJ));
}

/**
 * @return list<string>
 */
function trace(Step $step): array
{
    return array_map(fn ($query): string => $query->fiber.' '.$query->type->value, $step->queries);
}

it('runs the statements of every request in the order the run chooses', function () {
    $connection = schedulingConnection();
    $request = fn (string $sql) => fn () => $connection->select($sql);

    [$failures, $step] = schedule([$request('select 1'), $request('select 2')], new ScriptedBackend($connection), new ScriptedRun([2, 1]));

    expect($failures)->toBe([])
        ->and(trace($step))->toBe(['2 select', '1 select'])
        ->and(array_map(fn ($query): string => $query->sql, $step->queries))->toBe(['select 2', 'select 1']);
});

it('puts the connection back as it was and reports the deadlock', function () {
    $connection = simulatedConnection();
    $connection->beginTransaction();
    $grammar = $connection->getQueryGrammar();
    $both = fn (int $first, int $second) => function () use ($connection, $first, $second): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [$first]);
        $connection->select('select * from items where id = ? /*for update*/', [$second]);
    };

    expect(fn () => schedule([$both(1, 2), $both(2, 1)], new SimulatedBackend($connection), new ScriptedRun([1, 2]), on: $connection))->toThrow(Deadlock::class)
        ->and($connection->getQueryGrammar())->toBe($grammar)
        ->and($connection->transactionLevel())->toBe(1);
});

it('follows the transactions of every exploration run on one connection', function () {
    $connection = schedulingConnection();
    $transaction = fn (int $id) => function () use ($connection, $id): void {
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (?)', [$id]);
        $connection->commit();
    };

    schedule([$transaction(1)], new ScriptedBackend($connection));
    [, $step] = schedule([$transaction(2)], new ScriptedBackend($connection));

    expect(trace($step))->toBe(['1 begin', '1 insert', '1 commit']);
});

it('runs without a simulation, transactions included', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedBackend($connection);

    [$failures, $step] = schedule([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
        $connection->commit();
    }, fn () => $connection->select('select 1')], $backend, new ScriptedRun([2, 1]));

    expect($failures)->toBe([])
        ->and(trace($step))->toBe(['1 begin', '2 select', '1 insert', '1 commit']);
});

it('ignores transaction events when no exploration is running', function (string $event) {
    $connection = schedulingConnection();
    schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection));

    expect(fn () => $connection->getEventDispatcher()->dispatch(new $event($connection)))->not->toThrow(Exception::class);
})->with([TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class]);

it('keeps going with the other requests after one crashes', function (string $backend) {
    $connection = schedulingConnection();
    $backend = new $backend($connection);
    $request = fn (int $id) => function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select 1');
    };

    [, $step] = schedule([$request(1), $request(2)], $backend, new ScriptedRun([-1, 2]), mayCrash: true);

    expect(trace($step))->toBe(['1 begin', '2 begin', '1 crash', '2 select'])
        ->and($step->crashed)->toBeTrue();
})->with([ScriptedBackend::class, ScriptedSimulation::class]);

it('does not mark the step as crashed when no request crashes', function () {
    $connection = schedulingConnection();

    [, $step] = schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection), mayCrash: true);

    expect($step->crashed)->toBeFalse();
});

it('lets another request take the rows a crashed request held', function () {
    $connection = schedulingConnection();
    $holder = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->select('select 1');
    };
    $waiter = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
    };

    [$failures, $step] = schedule([$holder, $waiter], new ScriptedSimulation($connection), new ScriptedRun([1, -1, 2]), mayCrash: true);

    expect($failures)->toBe([])
        ->and(trace($step))->toBe(['1 begin', '2 begin', '1 select', '1 crash', '2 select']);
});

it('publishes nothing when no request writes', function () {
    $connection = schedulingConnection();
    $published = 0;

    schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection), atCommit: function () use (&$published): void {
        $published++;
    });

    expect($published)->toBe(0);
});

it('publishes a transaction when it commits if it wrote, and not when it only read or rolled back', function (string $end, string $sql, int $expected) {
    $connection = schedulingConnection();
    $published = [];
    $step = null;
    $request = function () use ($connection, $end, $sql): void {
        $connection->beginTransaction();
        $connection->statement($sql);
        $connection->{$end}();
    };

    [, $step] = schedule([$request], new ScriptedBackend($connection), atCommit: function () use (&$published, &$step): void {
        $published[] = 'published';
    });

    expect($published)->toHaveCount($expected);
})->with([
    'a write that commits' => ['commit', 'insert into items (id) values (1)', 1],
    'a read that commits' => ['commit', 'select 1', 0],
    'a write that rolls back' => ['rollBack', 'insert into items (id) values (1)', 0],
]);

it('publishes a transaction after its commit, not after its last statement', function () {
    $connection = schedulingConnection();
    $step = new Step('act', []);
    $seen = [];

    (new Scheduler($connection, new ScriptedRun, $step, false, new ScriptedBackend($connection), new ScriptedIsolation, function () use (&$seen, $step): void {
        $seen[] = trace($step);
    }))->run([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
        $connection->commit();
    }]);

    expect($seen)->toBe([['1 begin', '1 insert', '1 commit']]);
});

it('keeps the writes of the outer transaction when only an inner one rolls back', function () {
    $connection = simulatedConnection();
    $connection->beginTransaction();

    [$failures] = schedule([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert("insert into items (id, v) values (1, 'outer')");
        $connection->beginTransaction();
        $connection->insert("insert into items (id, v) values (2, 'inner')");
        $connection->rollBack();
        $connection->commit();
    }, fn () => $connection->select('select 1')], new SimulatedBackend($connection), atCommit: fn () => null, on: $connection);

    expect($failures)->toBe([])->and(storedItems($connection))->toBe(['1:outer']);
});

it('tells a backend without simulation about the transactions as well', function () {
    $connection = schedulingConnection();

    [, $step] = schedule([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->select('select 1');
        $connection->rollBack();
        $connection->commit();
        $connection->beginTransaction();
        $connection->rollBack();
    }], new ScriptedBackend($connection));

    expect(trace($step))->toBe(['1 begin', '1 select', '1 commit', '1 begin', '1 rollback']);
});

it('does not follow the transactions of a connection that is not the backend one', function () {
    $connection = schedulingConnection();
    $other = new Connection(new PDO('sqlite::memory:'), '', '', ['driver' => 'sqlite']);
    $other->setEventDispatcher($connection->getEventDispatcher());

    [, $step] = schedule([function () use ($connection, $other): void {
        $other->beginTransaction();
        $other->commit();
        $connection->select('select 1');
    }], new ScriptedBackend($connection));

    expect(trace($step))->toBe(['1 select']);
});

it('does not follow the transactions the exploration opens outside the requests', function () {
    $connection = schedulingConnection();

    [, $step] = schedule([fn () => $connection->insert('insert into items (id) values (1)')], new ScriptedBackend($connection), atCommit: fn () => $connection->transaction(fn () => null));

    expect(trace($step))->toBe(['1 insert']);
});

it('treats a statement that commits implicitly as a publication, on MySQL and MariaDB only', function (string $driver, array $expected) {
    $connection = schedulingConnection($driver);
    $published = [];
    $step = new Step('act', []);

    (new Scheduler($connection, new ScriptedRun, $step, false, new ScriptedBackend($connection), new ScriptedIsolation, function () use (&$published, $step): void {
        $published[] = trace($step);
    }))->run([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
        $connection->statement('create table extra (id integer)');
        $connection->insert('insert into items (id) values (2)');
        $connection->select('select 1');
        $connection->commit();
    }]);

    expect($published)->toBe($expected);
})->with([
    'mysql' => ['mysql', [['1 begin', '1 insert', '1 other'], ['1 begin', '1 insert', '1 other', '1 insert']]],
    'mariadb' => ['mariadb', [['1 begin', '1 insert', '1 other'], ['1 begin', '1 insert', '1 other', '1 insert']]],
    'pgsql' => ['pgsql', [['1 begin', '1 insert', '1 other', '1 insert', '1 select', '1 commit']]],
    'sqlite' => ['sqlite', [['1 begin', '1 insert', '1 other', '1 insert', '1 select', '1 commit']]],
]);

it('does not carry the implicit commit of a statement outside a transaction into the next transaction', function () {
    $connection = schedulingConnection('mysql');
    $step = new Step('act', []);
    $published = [];

    (new Scheduler($connection, new ScriptedRun, $step, false, new ScriptedBackend($connection), new ScriptedIsolation, function () use (&$published, $step): void {
        $published[] = trace($step);
    }))->run([function () use ($connection): void {
        $connection->statement('create table extra (id integer)');
        $connection->select('select 1');
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
        $connection->select('select 2');
        $connection->commit();
    }]);

    expect($published)->toBe([['1 other'], ['1 other', '1 select', '1 begin', '1 insert', '1 select', '1 commit']]);
});

it('holds a stalled statement back, without logging it, until another request frees something', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'select 1');

    [, $step] = schedule([fn () => $connection->select('select 1'), fn () => $connection->select('select 2')], new ScriptedBackend($connection), handle: $handle);

    expect(trace($step))->toBe(['2 select', '1 select']);
});

it('lets the others take the row a stalled statement was waiting for', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'for update');

    [$failures, $step] = schedule([holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 2, 1]), handle: $handle);

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '2 begin', '2 select', '1 select']);
});

it('publishes a stalled write once it really ran, not when it stalled', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    $published = 0;
    stallingOnce($connection, $handle, 'insert');

    schedule([fn () => $connection->insert('insert into items (id) values (1)'), fn () => $connection->select('select 1')], new ScriptedBackend($connection), new ScriptedRun([1, 2, 1]), atCommit: function () use (&$published): void {
        $published++;
    }, handle: $handle);

    expect($published)->toBe(1);
});

it('refuses to stall a statement that no request sent', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection), handle: $handle);

    expect(fn () => $handle->scheduler->stall())->toThrow(LogicException::class, 'A blocked statement must come from a request.');
});

it('logs a deadlock the database reported for a request and ignores one reported outside the requests', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    Scheduler::attach($connection);
    $connection->beforeExecuting(function (string $sql) use ($handle): void {
        $handle->scheduler->deadlocked('select victim');
    });

    [, $step] = schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection), handle: $handle);
    $handle->scheduler->deadlocked('select outside');

    expect(trace($step))->toBe(['1 select', '1 blocked'])
        ->and($step->queries[1]->sql)->toBe('select victim');
});

it('lets the requests that wait for a held row take it in either order', function () {
    $orders = array_map(function (int $index): string {
        $connection = schedulingConnection();
        [, $step] = schedule([holding($connection, 1, true), holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 1], [$index]));

        return implode(' ', array_slice(trace($step), 5));
    }, [0, 1]);

    expect($orders)->toBe(['2 select 3 select', '3 select 2 select']);
});

it('does not keep the row a request locked outside a transaction', function () {
    $connection = schedulingConnection();
    $autocommit = fn (bool $thenSelect) => function () use ($connection, $thenSelect): void {
        $connection->select('select * from items where id = ? /*for update*/', [1]);

        if ($thenSelect) {
            $connection->select('select 1');
        }
    };

    [$failures, $step] = schedule([holding($connection, 1, true), $autocommit(true), $autocommit(false)], new ScriptedSimulation($connection), new ScriptedRun([1, 1, 2]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '1 select', '1 select', '2 select', '2 select', '3 select']);
});

it('frees the rows of a request that ends inside a transaction', function () {
    $connection = schedulingConnection();

    [$failures, $step] = schedule([holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 2]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '2 begin', '1 select', '2 select']);
});

it('shows a statement the way the developer wrote it', function () {
    $connection = schedulingConnection();

    [, $step] = schedule([
        fn () => $connection->select('select `v` from items where id = ? /*for update*/', [3]),
        fn () => $connection->select('insert into "items" ("id") values (?) returning "id"', [4]),
        fn () => $connection->select('select * from items where id = ? /*for share*/', [5]),
    ], new ScriptedBackend($connection), new ScriptedRun([1, 2, 3]));

    expect(array_map(fn ($query): string => $query->sql, $step->queries))->toBe([
        'select v from items where id = 3 for update',
        'insert into items (id) values (4)',
        'select * from items where id = 5 for share',
    ]);
});

it('needs no rule to check for a statement that commits implicitly when nothing was written', function () {
    $connection = schedulingConnection('mysql');

    [$failures, $step] = schedule([fn () => $connection->statement('create table extra (id integer)')], new ScriptedBackend($connection));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 other']);
});

it('forgets the statements a stalled statement came after only as far as itself', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'select 2');

    [, $step] = schedule([function () use ($connection): void {
        $connection->select('select 1');
        $connection->select('select 2');
    }, fn () => $connection->select('select 3')], new ScriptedBackend($connection), new ScriptedRun([1, 1, 2, 1]), handle: $handle);

    expect(array_map(fn ($query): string => $query->sql, $step->queries))->toBe(['select 1', 'select 3', 'select 2']);
});

it('frees the rows of a transaction when it commits or rolls back, before the request ends', function (string $end) {
    $connection = schedulingConnection();

    [$failures, $step] = schedule([function () use ($connection, $end): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->{$end}();
        $connection->select('select 1');
    }, holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 2, 1]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '2 begin', '1 select', '1 '.strtolower($end), '2 select', '1 select']);
})->with(['commit', 'rollBack']);

function swallowTransactions(Connection $connection, int $level): void
{
    Closure::bind(function () use ($level): void {
        $this->transactions = $level;
    }, $connection, Connection::class)();
}

/**
 * @param  list<array{string, int}|Closure>  $first
 * @param  list<array{string, int}|Closure>  $second
 * @param  list<int>  $picks
 */
function coveredByAnotherOrder(array $first, array $second, array $picks, bool $transactional = false): bool
{
    $connection = simulatedConnection();
    $connection->beginTransaction();
    $request = fn (array $steps): Closure => function () use ($connection, $steps, $transactional): void {
        $transactional && $connection->beginTransaction();

        foreach ($steps as $step) {
            $step instanceof Closure ? $step() : $connection->statement($step[0], [$step[1]]);
        }
    };

    try {
        schedule([$request($first), $request($second)], new SimulatedBackend($connection), new ScriptedRun($picks), new Scope(new Container, [], new SharedState([])), on: $connection);
    } catch (Pruned) {
        return true;
    }

    return false;
}

it('does not explore the other order of two requests that write different rows, and does when they write the same row', function (string $table, string $column, string $key, int $first, int $second, bool $covered) {
    $update = "update {$table} set {$column} = 1 where {$key} = ?";

    expect(coveredByAnotherOrder([[$update, $first]], [[$update, $second]], [2, 1]))->toBe($covered);
})->with([
    'different rows' => ['items', 'v', 'id', 1, 2, true],
    'the same row' => ['items', 'v', 'id', 1, 1, false],
    'a table without a single primary key' => ['pairs', 'b', 'a', 1, 2, false],
]);

it('explores the other order when a request holds a write the simulator cannot place in a row', function (string $held, bool $covered) {
    $update = 'update items set v = 1 where id = ?';

    expect(coveredByAnotherOrder([[$held, 1], [$update, 2]], [[$update, 3]], [1, 2, 1], transactional: true))->toBe($covered);
})->with([
    'a write on one row' => ['update items set v = 1 where id = ?', true],
    'a delete' => ['delete from items where id = ?', false],
]);

it('explores the other order when a statement reads the row another request has written and not committed', function (int $read, bool $covered) {
    $update = 'update items set v = 1 where id = ?';
    $select = 'select * from items where id = ?';
    $change = function (): void {
        Registry::$count++;
    };

    try {
        expect(coveredByAnotherOrder([[$update, 1], [$update, 2]], [[$update, 3], $change, [$select, $read]], [2, 1, 2, 1], transactional: true))->toBe($covered);
    } finally {
        Registry::$count = 0;
    }
})->with([
    'the same row' => [1, false],
    'another row' => [4, true],
]);

it('explores the other order when the last statement changed what the requests share', function (bool $changing, bool $covered) {
    $change = function () use ($changing): void {
        Registry::$count += $changing ? 1 : 0;
    };
    $update = 'update items set v = 1 where id = ?';

    try {
        expect(coveredByAnotherOrder([[$update, 1]], [[$update, 2], $change, [$update, 3]], [2, 1]))->toBe($covered);
    } finally {
        Registry::$count = 0;
    }
})->with([
    'nothing changed' => [false, true],
    'a static changed' => [true, false],
]);

it('keeps what a request registers away from the others and from the check of a commit', function () {
    $connection = schedulingConnection();
    $app = new Container;
    $seen = [];
    $checked = [];
    $request = function (int $id, string $sql) use ($connection, $app, &$seen): Closure {
        return function () use ($connection, $app, $id, $sql, &$seen): void {
            $app->instance('flag', $id);
            $connection->statement($sql);
            $seen[$id] = $app->make('flag');
        };
    };

    schedule([$request(1, 'insert into items (id) values (1)'), $request(2, 'select 1')], new ScriptedBackend($connection), new ScriptedRun([1, 2]), new Scope($app, [], new SharedState([])), atCommit: function () use ($app, &$checked): void {
        $checked[] = $app->bound('flag');
    });

    expect($seen)->toBe([1 => 1, 2 => 2])
        ->and($checked)->toBe([false])
        ->and($app->bound('flag'))->toBeFalse();
});

it('shows a request its own uncommitted write after another request has read around it', function () {
    $connection = simulatedConnection();
    $connection->beginTransaction();
    $seen = [];
    $reader = function () use ($connection, &$seen): void {
        $seen[1] = $connection->select('select id from items');
    };
    $writer = function () use ($connection, &$seen): void {
        $connection->beginTransaction();
        $connection->insert("insert into items (id, v) values (1, 'a')");
        $seen[2] = $connection->select('select id from items');
    };

    schedule([$reader, $writer], new SimulatedBackend($connection), new ScriptedRun([2, 1, 2]), on: $connection);

    expect($seen[1])->toBe([])->and(array_column($seen[2], 'id'))->toBe([1]);
});

it('lets a request take a row another one locked outside a transaction', function () {
    $connection = schedulingConnection();
    $autocommit = function () use ($connection): void {
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->select('select 1');
    };

    [$failures, $step] = schedule([$autocommit, holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 2, 1]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['2 begin', '1 select', '2 select', '1 select']);
});

it('publishes the writes of a transaction the database ended without reporting a commit', function (bool $writes, string $backend, int $ambient) {
    $connection = schedulingConnection();
    $published = 0;

    foreach (range(1, $ambient) as $ignored) {
        $connection->beginTransaction();
    }

    [, $step] = schedule([function () use ($connection, $writes): void {
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->statement($writes ? 'insert into items (id) values (1)' : 'select 1');
        swallowTransactions($connection, 0);
        $connection->insert('insert into items (id) values (2)');
    }], new $backend($connection), atCommit: function () use (&$published): void {
        $published++;
    });

    expect(trace($step))->toBe($writes ? ['1 begin', '1 insert', '1 commit', '1 insert'] : ['1 begin', '1 select', '1 insert'])
        ->and($published)->toBe($writes ? 2 : 1);
})->with([true, false])->with([ScriptedBackend::class, ScriptedSimulation::class])->with([0, 1]);

it('keeps the outer transaction when the database ended only the inner one', function () {
    $connection = schedulingConnection();
    $published = 0;

    [, $step] = schedule([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->statement('insert into items (id) values (1)');
        swallowTransactions($connection, 1);
        $connection->select('select 2');
        $connection->rollBack();
    }], new ScriptedSimulation($connection), atCommit: function () use (&$published): void {
        $published++;
    });

    expect(trace($step))->toBe(['1 begin', '1 insert', '1 select', '1 rollback'])->and($published)->toBe(0);
});

it('lets another request take the rows of a transaction the database ended without reporting it', function () {
    $connection = schedulingConnection();
    $holder = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        swallowTransactions($connection, 0);
        $connection->select('select 1');
    };

    [$failures, $step] = schedule([$holder, holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 2, 1]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '2 begin', '1 select', '2 select', '1 select']);
});

it('takes back the writes of a crashed request from the transaction it began first, even when the database ended an inner one', function () {
    $connection = simulatedConnection();
    $connection->beginTransaction();
    $request = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert("insert into items (id, v) values (1, 'outer')");
        $connection->beginTransaction();
        $connection->insert("insert into items (id, v) values (2, 'inner')");
        swallowTransactions($connection, 2);
        $connection->select('select 1');
    };

    schedule([$request, fn () => $connection->select('select 2')], new SimulatedBackend($connection), new ScriptedRun([1, 1, -1, 2]), mayCrash: true, on: $connection);

    expect(storedItems($connection))->toBe([]);
});

it('explores the other order when the only thing in common is a row the other request has not committed', function () {
    $update = 'update items set v = 1 where id = ?';
    $change = function (): void {
        Registry::$count++;
    };

    try {
        expect(coveredByAnotherOrder([[$update, 1], [$update, 5]], [[$update, 3], $change, ['select * from items where id = ?', 3]], [2, 1, 2, 1], transactional: true))->toBeTrue();
    } finally {
        Registry::$count = 0;
    }
});

it('lets the next request take a row a request locked outside a transaction as soon as that statement ran', function () {
    $connection = schedulingConnection();
    $autocommit = function () use ($connection): void {
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->select('select 1');
    };

    [$failures, $step] = schedule([holding($connection, 1, true), $autocommit, holding($connection, 1)], new ScriptedSimulation($connection), new ScriptedRun([1, 1, 2, 3]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '3 begin', '1 select', '1 select', '2 select', '3 select', '2 select']);
});

it('leaves the order of the requests that wait for a row to the database when the backend does not simulate the queue', function () {
    $connection = schedulingConnection();

    [$failures, $step] = schedule([holding($connection, 1, true), holding($connection, 1), holding($connection, 1)], new ScriptedBackend($connection), new ScriptedRun([1, 1, 3, 2]));

    expect($failures)->toBe([])->and(trace($step))->toBe(['1 begin', '2 begin', '3 begin', '1 select', '1 select', '3 select', '2 select']);
});
