<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Delta;
use Eznix86\PestStates\Database\Rows;
use Illuminate\Database\SQLiteConnection;

/**
 * @return array{SQLiteConnection, Rows}
 */
function rowsOnSqlite(): array
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('pragma foreign_keys = on');
    $pdo->exec('create table rooms (id integer primary key, free integer)');
    $pdo->exec('create table tickets (id integer primary key, room_id integer references rooms (id) on delete cascade)');
    $pdo->exec('create table seats (row integer, number integer, taken integer, primary key (row, number))');
    $connection = new SQLiteConnection($pdo);

    return [$connection, new Rows($connection)];
}

/**
 * @return array<int, array<string, mixed>>
 */
function stored(SQLiteConnection $connection, string $table, string $order = 'id'): array
{
    return $connection->getPdo()->query('select * from '.$table.' order by '.$order)->fetchAll(PDO::FETCH_ASSOC);
}

it('reverts an update in place, so the rows that reference the row stay', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into rooms values (1, 5)');
    $connection->getPdo()->exec('insert into tickets values (7, 1)');

    $rows->revert(new Delta('rooms', [['id' => 1, 'free' => 4]], [['id' => 1, 'free' => 5]]));

    expect(stored($connection, 'rooms'))->toBe([['id' => 1, 'free' => 4]])
        ->and(stored($connection, 'tickets'))->toBe([['id' => 7, 'room_id' => 1]]);
});

it('reapplies an update in place, so the rows that reference the row stay', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into rooms values (1, 4)');
    $connection->getPdo()->exec('insert into tickets values (7, 1)');

    $rows->reapply(new Delta('rooms', [['id' => 1, 'free' => 4]], [['id' => 1, 'free' => 5]]));

    expect(stored($connection, 'rooms'))->toBe([['id' => 1, 'free' => 5]])
        ->and(stored($connection, 'tickets'))->toBe([['id' => 7, 'room_id' => 1]]);
});

it('reverts an insert by deleting the row, and a delete by inserting it back', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into rooms values (2, 9)');

    $rows->revert(new Delta('rooms', [['id' => 1, 'free' => 3]], [['id' => 2, 'free' => 9]]));

    expect(stored($connection, 'rooms'))->toBe([['id' => 1, 'free' => 3]]);
});

it('reapplies a delete and an insert in one delta', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into rooms values (1, 3)');
    $connection->getPdo()->exec('insert into rooms values (3, 6)');

    $rows->reapply(new Delta('rooms', [['id' => 1, 'free' => 3], ['id' => 3, 'free' => 6]], [['id' => 2, 'free' => 9], ['id' => 3, 'free' => 7]]));

    expect(stored($connection, 'rooms'))->toBe([['id' => 2, 'free' => 9], ['id' => 3, 'free' => 7]]);
});

it('matches rows by the whole composite key', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into seats values (1, 1, 0), (1, 2, 0)');

    $rows->reapply(new Delta('seats', [['row' => 1, 'number' => 2, 'taken' => 0]], [['row' => 1, 'number' => 2, 'taken' => 1]]));

    expect(stored($connection, 'seats', 'row, number'))->toBe([['row' => 1, 'number' => 1, 'taken' => 0], ['row' => 1, 'number' => 2, 'taken' => 1]]);
});

it('reads rows keyed by their primary key, and diffs two reads', function () {
    [$connection, $rows] = rowsOnSqlite();
    $connection->getPdo()->exec('insert into rooms values (1, 3), (2, 4)');
    $before = $rows->read('rooms');
    $connection->getPdo()->exec('update rooms set free = 0 where id = 1');
    $connection->getPdo()->exec('delete from rooms where id = 2');
    $connection->getPdo()->exec('insert into rooms values (3, 8)');

    $delta = $rows->diff('rooms', $before, $rows->read('rooms'));

    expect($delta->removed)->toBe([['id' => 1, 'free' => 3], ['id' => 2, 'free' => 4]])
        ->and($delta->added)->toBe([['id' => 1, 'free' => 0], ['id' => 3, 'free' => 8]]);
});
