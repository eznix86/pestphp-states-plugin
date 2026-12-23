<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Access;
use Eznix86\PestStates\Database\Footprint;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Database\SimulatedBackend;
use Eznix86\PestStates\Database\Statement;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedBackend;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedIsolation;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;

function simulation(int $requests = 2, bool $start = true): array
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('create table items (id integer primary key, v text)');
    $pdo->exec("insert into items (id, v) values (100, 'seed')");
    $connection = new SQLiteConnection($pdo);
    $connection->setEventDispatcher(new Dispatcher);
    $backend = new SimulatedBackend($connection);

    if ($start) {
        $backend->start(new Scheduler($connection, new Run, new Step('act', []), false, new ScriptedBackend($connection), new ScriptedIsolation), $requests);
    }

    return [$connection, $backend];
}

/**
 * @param  list<mixed>  $bindings
 */
function simulatedWrite(Connection $connection, SimulatedBackend $backend, int $id, string $sql, bool $transactional = true, array $bindings = []): void
{
    $backend->execute($id, Statement::parse($sql, $bindings), $transactional, fn () => $connection->statement($sql, $bindings));
}

/**
 * @return list<string>
 */
function simulatedRead(Connection $connection, SimulatedBackend $backend, int $id): array
{
    $rows = [];
    $sql = 'select id, v from items where id < 100 order by id';
    $backend->execute($id, Statement::parse($sql, []), false, function () use ($connection, $sql, &$rows): void {
        $rows = array_map(fn (object $row): string => $row->id.':'.$row->v, $connection->select($sql));
    });

    return $rows;
}

/**
 * @return list<string>
 */
function storedRows(Connection $connection): array
{
    return array_map(fn (object $row): string => $row->id.':'.$row->v, $connection->getPdo()->query('select id, v from items where id < 100 order by id')->fetchAll(PDO::FETCH_OBJ));
}

it('hides what a request has not committed from the others and shows it to the request itself', function () {
    [$connection, $backend] = simulation();

    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");

    expect(simulatedRead($connection, $backend, 1))->toBe([])
        ->and(simulatedRead($connection, $backend, 2))->toBe(['1:a'])
        ->and(storedRows($connection))->toBe(['1:a']);
});

it('shows a write to the others once its request commits', function () {
    [$connection, $backend] = simulation();

    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");
    $backend->commit(2);

    expect(simulatedRead($connection, $backend, 1))->toBe(['1:a']);
});

it('shows a write that was not in a transaction to the others at once', function () {
    [$connection, $backend] = simulation();

    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')", false);

    expect(simulatedRead($connection, $backend, 1))->toBe(['1:a']);
});

it('hides several writes to the same row and puts them back in order', function () {
    [$connection, $backend] = simulation();

    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");
    simulatedWrite($connection, $backend, 2, "update items set v = 'b' where id = 1");

    expect(simulatedRead($connection, $backend, 1))->toBe([])
        ->and(storedRows($connection))->toBe(['1:b'])
        ->and(simulatedRead($connection, $backend, 2))->toBe(['1:b']);
});

it('hides an update and a delete of a committed row until they commit', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'a'), (2, 'b')", false);

    simulatedWrite($connection, $backend, 2, "update items set v = 'changed' where id = 1");
    simulatedWrite($connection, $backend, 2, 'delete from items where id = 2');

    expect(simulatedRead($connection, $backend, 1))->toBe(['1:a', '2:b'])
        ->and(simulatedRead($connection, $backend, 2))->toBe(['1:changed']);
});

it('puts back what a read hid even when the read fails', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");

    $read = fn () => $backend->execute(1, Statement::parse('select * from missing', []), false, fn () => $connection->select('select * from missing'));

    expect($read)->toThrow(Throwable::class)
        ->and(storedRows($connection))->toBe(['1:a']);
});

it('looks at the committed state only, and puts everything back afterwards', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'a')");
    $backend->commit(1);
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (2, 'b')");
    $seen = [];

    $backend->committed(function () use ($connection, $backend, &$seen): void {
        $seen[] = storedRows($connection);
        $backend->executed();
        $seen[] = storedRows($connection);
    });

    expect($seen)->toBe([['1:a'], ['1:a']])
        ->and(storedRows($connection))->toBe(['1:a', '2:b']);
});

it('puts the uncommitted writes back after a look that fails, and stops looking', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");

    expect(fn () => $backend->committed(fn () => throw new RuntimeException('look failed')))->toThrow(RuntimeException::class, 'look failed')
        ->and(storedRows($connection))->toBe(['1:a']);

    $backend->committed(fn () => null);
    $backend->executed();

    expect(storedRows($connection))->toBe(['1:a']);
});

it('takes back the writes of a request from a mark and keeps the earlier ones, its own and the others', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'kept')");
    simulatedWrite($connection, $backend, 2, "update items set v = 'other' where id = 1");
    $mark = $backend->mark();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (2, 'undone')");
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (3, 'later')");

    $backend->undo(1, $mark);

    expect(storedRows($connection))->toBe(['1:other', '3:later']);
});

it('takes back a write that was an update by running it again', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'a')", false);
    simulatedWrite($connection, $backend, 1, "update items set v = 'x' where id = 1");
    $mark = $backend->mark();
    simulatedWrite($connection, $backend, 1, "update items set v = 'y' where id = 1");

    $backend->undo(1, $mark);

    expect(storedRows($connection))->toBe(['1:x']);
});

it('does nothing when a request undoes a mark it has written nothing after', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'a')");

    $backend->undo(1, $backend->mark());

    expect(storedRows($connection))->toBe(['1:a']);
});

it('undoes a request while a read of another request has the writes hidden', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (1, 'a')");
    $mark = $backend->mark();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (2, 'b')");
    $inside = [];

    $backend->execute(1, Statement::parse('select * from items', []), true, function () use ($connection, $backend, $mark, &$inside): void {
        $connection->select('select * from items');
        $backend->undo(1, $mark);
        $inside = storedRows($connection);
    });

    expect(storedRows($connection))->toBe(['1:a'])->and($inside)->toBe(['1:a']);
});

it('aborts a request by undoing from its first mark, or leaves it alone without one', function () {
    [$connection, $backend] = simulation();
    $mark = $backend->mark();
    simulatedWrite($connection, $backend, 1, "insert into items (id, v) values (1, 'a')");
    simulatedWrite($connection, $backend, 2, "insert into items (id, v) values (2, 'b')");

    $backend->abort(1, null);

    expect(storedRows($connection))->toBe(['1:a', '2:b']);

    $backend->abort(1, $mark);

    expect(storedRows($connection))->toBe(['2:b']);
});

it('runs a write it cannot place in a table as it is', function () {
    [$connection, $backend] = simulation();
    $ran = 0;

    $backend->execute(1, Statement::parse('delete from (select 1)', []), true, function () use (&$ran): void {
        $ran++;
    });

    expect($ran)->toBe(1);
});

it('refuses a write on a table it cannot track only when several requests run', function (int $requests, bool $refused) {
    [$connection, $backend] = simulation($requests);
    $connection->getPdo()->exec('create table notes (body text)');
    $write = fn () => simulatedWrite($connection, $backend, 1, "insert into notes (body) values ('x')");

    $refused ? expect($write)->toThrow(LogicException::class, 'The table [notes] has no primary key') : expect($write)->not->toThrow(LogicException::class);
})->with([[1, false], [2, true]]);

it('says which rows a statement reads or writes and which writes its request has open', function () {
    [$connection, $backend] = simulation();
    simulatedWrite($connection, $backend, 1, 'update items set v = 1 where id = ?', bindings: [7]);
    simulatedWrite($connection, $backend, 2, 'update items set v = 1 where id = ?', bindings: [8]);
    simulatedWrite($connection, $backend, 1, 'update items set v = 1 where id = ?', false, [9]);

    $footprint = $backend->footprint(1, Statement::parse('select * from items where id = ?', [5]));

    expect($footprint->access)->toEqual(new Access('items', '["5"]', false))
        ->and($footprint->open)->toEqual([new Access('items', '["7"]', true)])
        ->and($backend->footprint(2, Statement::parse('select * from items where id = ?', [5]))->open)->toEqual([new Access('items', '["8"]', true)]);
});

it('knows nothing about a statement it cannot reduce, or about a request that has a write it cannot reduce open', function () {
    [$connection, $backend] = simulation();

    expect($backend->footprint(1, Statement::parse('delete from items where id = ?', [5]))->access)->toBeNull();

    simulatedWrite($connection, $backend, 1, 'delete from items where id = ?', bindings: [7]);

    expect($backend->footprint(1, Statement::parse('select * from items where id = ?', [5])))->toEqual(Footprint::unknown())
        ->and($backend->footprint(2, Statement::parse('select * from items where id = ?', [5]))->access)->toEqual(new Access('items', '["5"]', false));
});

it('reads a table without a single primary key as a whole', function () {
    [$connection, $backend] = simulation();
    $connection->getPdo()->exec('create table pairs (a integer, b integer, primary key (a, b))');

    expect($backend->footprint(1, Statement::parse('select * from pairs where a = ?', [1]))->access)->toEqual(new Access('pairs', '*', false));
});

it('puts the transaction level of the connection back when the exploration ends', function () {
    [$connection, $backend] = simulation(start: false);
    $connection->beginTransaction();
    $backend->start(new Scheduler($connection, new Run, new Step('act', []), false, new ScriptedBackend($connection), new ScriptedIsolation), 2);
    $connection->beginTransaction();
    $connection->beginTransaction();

    $backend->finish();

    expect($connection->transactionLevel())->toBe(1);
});

it('puts the grammar of the connection back when the exploration ends', function () {
    [$connection, $backend] = simulation(start: false);
    $grammar = $connection->getQueryGrammar();
    $backend->start(new Scheduler($connection, new Run, new Step('act', []), false, new ScriptedBackend($connection), new ScriptedIsolation), 2);

    expect($connection->getQueryGrammar())->not->toBe($grammar);

    $backend->finish();

    expect($connection->getQueryGrammar())->toBe($grammar);
});

it('can finish an exploration that never started', function () {
    [$connection, $backend] = simulation(start: false);
    $grammar = $connection->getQueryGrammar();

    $backend->finish();

    expect($connection->getQueryGrammar())->toBe($grammar)->and($connection->transactionLevel())->toBe(0);
});

it('does not hide anything from a single request and does not say it probes', function () {
    [$connection, $backend] = simulation(1);

    expect($backend->probes())->toBeFalse()
        ->and($backend->level(1))->toBe(0)
        ->and($backend->owns($connection))->toBeTrue()
        ->and($backend->owns(new Connection(new PDO('sqlite::memory:'))))->toBeFalse();
});

it('refuses a write it cannot place in a table when several requests run, and says which statement', function () {
    [$connection, $backend] = simulation();
    $statement = Statement::parse('with bumped as (select 1 as n) update items set v = 1 where id = 1', []);
    $ran = false;

    expect(fn () => $backend->execute(1, $statement, true, function () use (&$ran): void {
        $ran = true;
    }))->toThrow(LogicException::class, 'The statement [with bumped as (select 1 as n) update items set v = 1 where id = 1] writes in a way the simulator cannot track')
        ->and($ran)->toBeFalse();
});

it('cuts a long statement short in the message that refuses it', function () {
    [$connection, $backend] = simulation();
    $statement = Statement::parse('with bumped as (select 1 as n) update items set v = 1 where id in (select id from items where id > 1000000 and id < 2000000)', []);

    expect(fn () => $backend->execute(1, $statement, true, fn () => null))->toThrow(LogicException::class, '[with bumped as (select 1 as n) update items set v = 1 where id in (select id ...]');
});

it('runs a write it cannot place in a table for a single request', function () {
    [$connection, $backend] = simulation(1);
    $ran = false;

    $backend->execute(1, Statement::parse('with bumped as (select 1 as n) update items set v = 1 where id = 1', []), true, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeTrue();
});

it('runs a read through a common table expression for several requests', function () {
    [$connection, $backend] = simulation();
    $ran = false;

    $backend->execute(1, Statement::parse('with seen as (select 1 as n) select n from seen', []), false, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeTrue();
});
