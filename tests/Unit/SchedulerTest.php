<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Access;
use Eznix86\PestStates\Database\Backend;
use Eznix86\PestStates\Database\Deadlock;
use Eznix86\PestStates\Database\Footprint;
use Eznix86\PestStates\Database\Pruned;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedBackend;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedIsolation;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedRun;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedSimulation;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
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
function schedule(array $requests, Backend $backend, ?ScriptedRun $run = null, ?ScriptedIsolation $isolation = null, bool $mayCrash = false, ?Closure $atCommit = null, ?stdClass $handle = null): array
{
    $connection = $backend instanceof ScriptedBackend || $backend instanceof ScriptedSimulation ? $backend->connection : throw new LogicException('Scripted backends only.');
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

function itemsFootprint(): Closure
{
    return fn (int $id, $statement): Footprint => new Footprint(new Access('items', json_encode([(string) $id]), true));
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

it('leaves the isolation and finishes the backend even when the requests deadlock', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedBackend($connection);
    $isolation = new ScriptedIsolation;
    $row = fn (int $first, int $second) => function () use ($connection, $first, $second): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [$first]);
        $connection->select('select * from items where id = ? /*for update*/', [$second]);
    };

    expect(fn () => schedule([$row(1, 2), $row(2, 1)], $backend, new ScriptedRun([1, 2]), $isolation))->toThrow(Deadlock::class)
        ->and($isolation->log)->toContain('leave')
        ->and(end($backend->log))->toBe('finish');
});

it('enters each request in the backend and the isolation before it starts and before each of its statements', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedBackend($connection);
    $isolation = new ScriptedIsolation;
    $seen = [];
    $request = function (int $id) use ($connection, $isolation, &$seen): Closure {
        return function () use ($connection, $isolation, $id, &$seen): void {
            $connection->select('select 1');
            $seen[] = $id.' under '.$isolation->current;
        };
    };

    schedule([$request(1), $request(2)], $backend, new ScriptedRun([2, 1]), $isolation);

    expect($backend->log)->toBe(['start 2', 'enter 1', 'enter 2', 'enter 2', 'enter 1', 'finish'])
        ->and($isolation->log)->toBe(['enter 1', 'enter 2', 'enter 2', 'enter 1', 'leave'])
        ->and($seen)->toBe(['2 under 2', '1 under 1']);
});

it('tells the simulation after each statement that ran on its own connection and ignores the others', function () {
    $connection = schedulingConnection();
    $other = new Connection(new PDO('sqlite::memory:'), '', '', ['driver' => 'sqlite']);
    $other->setEventDispatcher($connection->getEventDispatcher());
    $backend = new ScriptedSimulation($connection);

    schedule([fn () => $other->select('select 1')], $backend);

    expect($backend->log)->not->toContain('executed');

    schedule([fn () => $connection->select('select 1')], $backend);

    expect(array_count_values($backend->log)['executed'])->toBe(1);
});

it('listens to a connection once however many explorations run on it', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);

    schedule([fn () => $connection->select('select 1')], $backend);
    $backend->log = [];
    schedule([fn () => $connection->select('select 1')], $backend);

    expect(array_count_values($backend->log)['executed'])->toBe(1);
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

    expect(fn () => $connection->getEventDispatcher()->dispatch(new $event($connection)))->not->toThrow(Throwable::class);
})->with([TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class]);

it('keeps going with the other requests after one crashes, and tells the backend where it crashed', function (string $backend) {
    $connection = schedulingConnection();
    $backend = new $backend($connection);
    $request = fn (int $id) => function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select 1');
    };

    [, $step] = schedule([$request(1), $request(2)], $backend, new ScriptedRun([-1, 2]), mayCrash: true);

    expect(trace($step))->toBe(['1 begin', '2 begin', '1 crash', '2 select'])
        ->and($step->crashed)->toBeTrue()
        ->and($backend->log)->toContain('abort 1 '.($backend instanceof ScriptedSimulation ? '1' : '0'));
})->with([ScriptedBackend::class, ScriptedSimulation::class]);

it('does not mark the step as crashed when no request crashes', function () {
    $connection = schedulingConnection();

    [, $step] = schedule([fn () => $connection->select('select 1')], new ScriptedBackend($connection), mayCrash: true);

    expect($step->crashed)->toBeFalse();
});

it('frees the rows a crashed request held', function () {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, -1, 2]);
    $holder = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->select('select 1');
    };
    $waiter = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
    };

    schedule([$holder, $waiter], new ScriptedSimulation($connection), $run, mayCrash: true);

    expect($run->offered)->toBe([[1, 2, -1, -2], [1, -1], [2, -2]]);
});

it('publishes a write once it is visible and never a read', function () {
    $connection = schedulingConnection();
    $isolation = new ScriptedIsolation;
    $backend = new ScriptedBackend($connection);
    $published = [];
    $atCommit = function () use ($isolation, &$published): void {
        $published[] = $isolation->current;
    };

    schedule([
        fn () => $connection->insert('insert into items (id) values (1)'),
        fn () => $connection->select('select 1'),
        fn () => $connection->insert('insert into items (id) values (2)'),
    ], $backend, new ScriptedRun([1, 2, 3]), $isolation, atCommit: $atCommit);

    expect($published)->toBe([null, null])
        ->and(array_count_values($backend->log)['committed'])->toBe(2);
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

it('undoes from the mark of the transaction that rolled back and commits at the outermost level', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);

    schedule([function () use ($connection): void {
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (2)');
        $connection->rollBack();
        $connection->commit();
    }], $backend, atCommit: fn () => null);

    expect(array_values(array_filter($backend->log, fn (string $entry): bool => preg_match('/^(mark|undo|commit \d)/', $entry) === 1)))
        ->toBe(['mark', 'mark', 'undo 1 2', 'commit 1']);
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

it('commits a transaction the backend says is over even though no commit was reported', function (bool $writes, string $backendClass) {
    $connection = schedulingConnection();
    $backend = new $backendClass($connection);
    $published = 0;

    [, $step] = schedule([function () use ($connection, $backend, $writes): void {
        $connection->beginTransaction();
        $connection->statement($writes ? 'insert into items (id) values (1)' : 'select 1');
        $backend->levels[1] = 0;
        $connection->select('select 2');
    }], $backend, atCommit: function () use (&$published): void {
        $published++;
    });

    expect(trace($step))->toBe($writes ? ['1 begin', '1 insert', '1 commit', '1 select'] : ['1 begin', '1 select', '1 select'])
        ->and($published)->toBe($writes ? 1 : 0)
        ->and(in_array('commit 1', $backend->log, true))->toBe($writes && $backend instanceof ScriptedSimulation);
})->with([true, false])->with([ScriptedBackend::class, ScriptedSimulation::class]);

it('keeps the outer transaction when the backend says only the inner one is over', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $published = 0;

    [, $step] = schedule([function () use ($connection, $backend): void {
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->statement('insert into items (id) values (1)');
        $backend->levels[1] = 1;
        $connection->select('select 2');
        $connection->rollBack();
    }], $backend, atCommit: function () use (&$published): void {
        $published++;
    });

    expect(trace($step))->toBe(['1 begin', '1 insert', '1 select', '1 rollback'])
        ->and($published)->toBe(0)
        ->and($backend->log)->toContain('undo 1 1');
});

it('frees the rows of a transaction the backend says is over', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $run = new ScriptedRun([1, 2, 1]);
    $holder = function () use ($connection, $backend): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $backend->levels[1] = 0;
        $connection->select('select 1');
    };
    $waiter = function () use ($connection): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
    };

    schedule([$holder, $waiter], $backend, $run);

    expect($run->offered)->toBe([[1, 2], [1, 2], [1]]);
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

it('publishes a statement that commits implicitly once it ran', function () {
    $connection = schedulingConnection('mysql');
    $step = new Step('act', []);
    $published = [];

    (new Scheduler($connection, new ScriptedRun, $step, false, new ScriptedBackend($connection), new ScriptedIsolation, function () use (&$published, $step): void {
        $published[] = trace($step);
    }))->run([fn () => $connection->statement('create table extra (id integer)')]);

    expect($published)->toBe([['1 other']]);
});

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
    $run = new ScriptedRun([1, 2, 1]);
    stallingOnce($connection, $handle, 'select 1');

    [, $step] = schedule([fn () => $connection->select('select 1'), fn () => $connection->select('select 2')], new ScriptedBackend($connection), $run, handle: $handle);

    expect($run->offered)->toBe([[1, 2], [2], [1]])
        ->and(trace($step))->toBe(['2 select', '1 select']);
});

it('lets the others take the row a stalled statement was waiting for', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    $run = new ScriptedRun([1, 2, 1]);
    stallingOnce($connection, $handle, 'for update');

    schedule([holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), $run, handle: $handle);

    expect($run->offered)->toBe([[1, 2], [2], [1]]);
});

it('publishes a stalled write once it really ran, not when it stalled', function () {
    $connection = schedulingConnection();
    $handle = new stdClass;
    $backend = new ScriptedBackend($connection);
    stallingOnce($connection, $handle, 'insert');

    schedule([fn () => $connection->insert('insert into items (id) values (1)'), fn () => $connection->select('select 1')], $backend, new ScriptedRun([1, 2, 1]), atCommit: fn () => null, handle: $handle);

    expect(array_count_values($backend->log)['committed'])->toBe(1);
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

it('lets the database settle a lock conflict when the backend probes, and reports a deadlock when it does not', function (bool $probing) {
    $connection = schedulingConnection();
    $backend = new ScriptedBackend($connection);
    $backend->probing = $probing;
    $both = fn (int $first, int $second) => function () use ($connection, $first, $second): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [$first]);
        $connection->select('select * from items where id = ? /*for update*/', [$second]);
    };
    $run = new ScriptedRun([1, 2, 1]);

    $outcome = fn () => schedule([$both(1, 2), $both(2, 1)], $backend, $run);

    if ($probing) {
        $outcome();
        expect($run->offered)->toBe([[1, 2], [1, 2], [1, 2], [2]]);

        return;
    }

    expect($outcome)->toThrow(Deadlock::class);
})->with([true, false]);

it('offers only the requests that can run while another one holds the row, even when the backend probes', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedBackend($connection);
    $backend->probing = true;
    $run = new ScriptedRun([1, 1, 2]);

    schedule([holding($connection, 1, true), holding($connection, 1)], $backend, $run);

    expect($run->offered)->toBe([[1, 2], [1], [2]]);
});

it('queues the requests that arrive at a held row, in the order the run chooses', function () {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, 1, 3, 2], [1]);

    [, $step] = schedule([holding($connection, 1, true), holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), $run);

    expect($run->offered)->toBe([[1, 2, 3], [1], [3], [2]])
        ->and($run->asked)->toBe([['queue', 2]]);
});

it('leaves the queue to the database when the backend does not simulate it', function () {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, 1, 3, 2]);

    schedule([holding($connection, 1, true), holding($connection, 1), holding($connection, 1)], new ScriptedBackend($connection), $run);

    expect($run->offered)->toBe([[1, 2, 3], [1], [2, 3], [2]])
        ->and($run->asked)->toBe([]);
});

it('does not keep the row a request locked outside a transaction', function () {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, 1, 2]);
    $holder = holding($connection, 1, true);
    $autocommit = fn (bool $thenSelect) => function () use ($connection, $thenSelect): void {
        $connection->select('select * from items where id = ? /*for update*/', [1]);

        if ($thenSelect) {
            $connection->select('select 1');
        }
    };

    schedule([$holder, $autocommit(true), $autocommit(false)], new ScriptedSimulation($connection), $run);

    expect($run->offered)->toBe([[1, 2, 3], [1], [2], [2, 3], [3]]);
});

it('frees the rows of a request that ends inside a transaction', function () {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, 2]);

    schedule([holding($connection, 1), holding($connection, 1)], new ScriptedSimulation($connection), $run);

    expect($run->offered)->toBe([[1, 2], [2]]);
});

it('offers the requests that commute after the one that cannot be skipped, when the last step changed nothing', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $backend->footprints = itemsFootprint();
    $run = new ScriptedRun([2, 2, 1]);
    $step = fn () => $connection->select('select 1');

    try {
        schedule([$step, function () use ($connection): void {
            $connection->select('select 2');
            $connection->select('select 3');
        }], $backend, $run);
    } catch (Pruned) {
    }

    expect($run->offered)->toBe([[1, 2], [2, 1], [1]]);
});

it('keeps the order when the last step changed what the requests share', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $backend->footprints = itemsFootprint();
    $isolation = new ScriptedIsolation;
    $run = new ScriptedRun([2, 2, 1]);

    try {
        schedule([fn () => $connection->select('select 1'), function () use ($connection, $isolation): void {
            $connection->select('select 2');
            $isolation->shared = 'changed';
            $connection->select('select 3');
        }], $backend, $run, $isolation);
    } catch (Pruned) {
    }

    expect($run->offered)->toBe([[1, 2], [1, 2], [1]]);
});

it('prunes a step that another order of the same queries already covers', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $backend->footprints = itemsFootprint();

    $explore = function (array $picks, bool $changing = false, bool $reducible = true) use ($connection, $backend) {
        $isolation = new ScriptedIsolation;

        return schedule([fn () => $connection->select('select 1'), function () use ($connection, $isolation, $changing): void {
            $connection->select('select 2');
            $isolation->shared = $changing ? 'changed' : '';
            $connection->select('select 3');
        }], $backend, new ScriptedRun($picks, reducible: $reducible), $isolation);
    };

    expect(fn () => $explore([2, 1]))->toThrow(Pruned::class, 'Another order of the same queries covers this one.')
        ->and(fn () => $explore([2, 2, 1]))->toThrow(Pruned::class)
        ->and(fn () => $explore([1, 2, 2]))->not->toThrow(Pruned::class)
        ->and(fn () => $explore([2, 1], changing: true))->not->toThrow(Pruned::class)
        ->and(fn () => $explore([2, 1], reducible: false))->not->toThrow(Pruned::class);
});

it('treats a stalled statement as a step that changed nothing', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $backend->footprints = itemsFootprint();
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'select 2');

    expect(fn () => schedule([fn () => $connection->select('select 1'), fn () => $connection->select('select 2')], $backend, new ScriptedRun([2, 1]), handle: $handle))->toThrow(Pruned::class);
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

it('does not take a stalled step for one that ran when the others go on', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $backend->footprints = itemsFootprint();
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'select 1');
    $run = new ScriptedRun([2, 1, 2, 1]);

    try {
        schedule([fn () => $connection->select('select 1'), function () use ($connection): void {
            $connection->select('select 2');
            $connection->select('select 3');
        }], $backend, $run, handle: $handle);
    } catch (Pruned) {
    }

    expect($run->offered)->toBe([[1, 2], [2, 1], [2], [1]]);
});

it('keeps the others waiting when the backend level drops for a request that holds no transaction', function () {
    $connection = schedulingConnection();
    $backend = new ScriptedSimulation($connection);
    $handle = new stdClass;
    stallingOnce($connection, $handle, 'select 3');
    $run = new ScriptedRun([2, 1, 1]);

    schedule([function () use ($backend, $connection): void {
        $backend->levels[1] = 2;
        $connection->select('select 1');
        $backend->levels[1] = 0;
        $connection->select('select 2');
    }, fn () => $connection->select('select 3')], $backend, $run, handle: $handle);

    expect($run->offered)->toBe([[1, 2], [1], [1], [2]]);
});

it('frees the rows of a transaction when it commits or rolls back, before the request ends', function (string $end) {
    $connection = schedulingConnection();
    $run = new ScriptedRun([1, 2, 1]);

    schedule([function () use ($connection, $end): void {
        $connection->beginTransaction();
        $connection->select('select * from items where id = ? /*for update*/', [1]);
        $connection->{$end}();
        $connection->select('select 1');
    }, holding($connection, 1)], new ScriptedSimulation($connection), $run);

    expect($run->offered)->toBe([[1, 2], [1, 2], [1]]);
})->with(['commit', 'rollBack']);
