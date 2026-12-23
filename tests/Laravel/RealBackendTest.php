<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\RealBackend;
use Eznix86\PestStates\Database\RealConnections;
use Eznix86\PestStates\Database\Scheduler;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\EmbeddedConnector;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\EmbeddedPdo;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedIsolation;
use Eznix86\PestStates\Tests\Fixtures\Scheduling\ScriptedRun;
use Illuminate\Support\Facades\DB;

function embedded(string $driver): RealConnections
{
    app()->bind('db.connector.'.$driver, EmbeddedConnector::class);
    config()->set('database.connections.embedded', ['driver' => $driver, 'database' => 'embedded']);

    return new RealConnections(app(), 'embedded');
}

/**
 * @param  list<Closure(): mixed>  $requests
 * @return array{array<int, Throwable>, Step}
 */
function runOnReal(RealConnections $real, array $requests, ?ScriptedRun $run = null, bool $mayCrash = false, ?Closure $atCommit = null, ?RealBackend $backend = null): array
{
    $step = new Step('act', []);
    $failures = (new Scheduler($real->main(), $run ?? new ScriptedRun, $step, $mayCrash, $backend ?? new RealBackend($real), new ScriptedIsolation, $atCommit))->run($requests);

    return [$failures, $step];
}

/**
 * @return list<string>
 */
function embeddedTrace(Step $step): array
{
    return array_map(fn ($query): string => $query->fiber.' '.$query->type->value, $step->queries);
}

function lockingRow(int $row): Closure
{
    return function () use ($row): void {
        DB::connection('embedded')->beginTransaction();
        DB::connection('embedded')->select('select * from items where id = ? /*for update*/', [$row]);
    };
}

it('gives every request its own connection and puts the main one back afterwards', function (string $driver) {
    $real = embedded($driver);
    $seen = [];
    $request = function () use (&$seen): void {
        $seen[] = DB::connection('embedded');
    };

    [$failures] = runOnReal($real, [$request, $request]);

    expect($failures)->toBe([])
        ->and($seen)->toHaveCount(2)
        ->and($seen[0])->not->toBe($seen[1])
        ->and($seen[0])->not->toBe($real->main())
        ->and($seen[1])->not->toBe($real->main())
        ->and(DB::connection('embedded'))->toBe($real->main());
})->with(['mysql', 'mariadb', 'pgsql']);

it('puts each request on its own connection whenever it runs a statement', function (string $driver) {
    $real = embedded($driver);
    $seen = [];
    $request = function (int $id) use (&$seen): Closure {
        return function () use ($id, &$seen): void {
            DB::connection('embedded')->select('select 1');
            $seen[$id] = DB::connection('embedded');
        };
    };

    runOnReal($real, [$request(1), $request(2)], new ScriptedRun([2, 1]));

    expect($seen[1])->not->toBe($seen[2])->and($seen[1])->not->toBe($real->main());
})->with(['mysql', 'pgsql']);

it('only follows the statements of the connections it opened', function () {
    $real = embedded('pgsql');

    [, $step] = runOnReal($real, [function () use ($real): void {
        $real->main()->select('select 1');
        DB::connection('embedded')->select('select 2');
    }]);

    expect(array_map(fn ($query): string => $query->sql, $step->queries))->toBe(['select 2']);
});

it('rolls back what a request left open when the run ends', function (string $driver) {
    $real = embedded($driver);
    $connections = [];

    runOnReal($real, [function () use (&$connections): void {
        $connections[] = $connection = DB::connection('embedded');
        $connection->beginTransaction();
        $connection->insert('insert into items (id) values (1)');
    }, function () use (&$connections): void {
        $connections[] = DB::connection('embedded');
        DB::connection('embedded')->select('select 1');
    }]);

    expect($connections[0]->transactionLevel())->toBe(0)
        ->and($connections[0]->selectOne('select count(*) as n from items')->n)->toBe(0)
        ->and($connections[1]->transactionLevel())->toBe(0);
})->with(['mysql', 'pgsql']);

it('rolls back every level of a transaction that is left open', function () {
    $real = embedded('pgsql');
    $connections = [];

    runOnReal($real, [function () use (&$connections): void {
        $connections[] = $connection = DB::connection('embedded');
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->select('select 1');
    }]);

    expect($connections[0]->transactionLevel())->toBe(0);
});

it('rolls back the transaction of a request that crashes, before the others go on', function (int $depth) {
    $real = embedded('pgsql');
    $levels = [];
    $connections = [];

    runOnReal($real, [function () use (&$connections, $depth): void {
        $connections[] = $connection = DB::connection('embedded');

        foreach (range(1, $depth) as $ignored) {
            $connection->beginTransaction();
        }

        $connection->select('select 1');
    }, function () use (&$connections, &$levels): void {
        DB::connection('embedded')->select('select 2');
        $levels[] = $connections[0]->transactionLevel();
    }], new ScriptedRun([-1, 2]), mayCrash: true);

    expect($levels)->toBe([0]);
})->with([1, 2]);

it('opens one connection for each request and no more', function () {
    $real = embedded('pgsql');
    $before = EmbeddedConnector::$opened;

    runOnReal($real, [fn () => DB::connection('embedded')->select('select 1'), fn () => DB::connection('embedded')->select('select 1'), fn () => DB::connection('embedded')->select('select 1')]);

    expect(EmbeddedConnector::$opened - $before)->toBe(3);
});

it('leaves a crashed request that holds no transaction alone', function () {
    $real = embedded('pgsql');

    [$failures, $step] = runOnReal($real, [fn () => DB::connection('embedded')->select('select 1')], new ScriptedRun([-1]), mayCrash: true);

    expect($failures)->toBe([])->and($step->crashed)->toBeTrue();
});

it('looks at what is committed through the main connection', function () {
    $real = embedded('pgsql');
    $looked = [];

    runOnReal($real, [fn () => DB::connection('embedded')->insert('insert into items (id) values (1)')], atCommit: function () use (&$looked, $real): void {
        $looked[] = DB::connection('embedded') === $real->main();
    });

    expect($looked)->toBe([true])->and(DB::connection('embedded'))->toBe($real->main());
});

it('leaves the lock conflicts to the database, which settles them', function () {
    $real = embedded('pgsql');

    [$failures, $step] = runOnReal($real, [function (): void {
        lockingRow(1)();
        DB::connection('embedded')->select('select * from items where id = ? /*for update*/', [2]);
    }, function (): void {
        lockingRow(2)();
        DB::connection('embedded')->select('select * from items where id = ? /*for update*/', [1]);
    }], new ScriptedRun([1, 2, 1]));

    expect($failures)->toBe([])
        ->and(embeddedTrace($step))->toBe(['1 begin', '2 begin', '1 select', '2 select', '1 select', '2 select']);
});

it('puts a statement the database refuses to wait for behind the requests that can go on', function () {
    $real = embedded('pgsql');
    EmbeddedPdo::$lockTimeouts = 1;

    [$failures, $step] = runOnReal($real, [lockingRow(1), lockingRow(1)]);

    expect($failures)->toBe([])
        ->and(EmbeddedPdo::$lockTimeouts)->toBe(0)
        ->and(embeddedTrace($step))->toBe(['1 begin', '2 begin', '2 select', '1 select']);
});

it('publishes a transaction that wrote before a statement the database refused to wait for', function () {
    $real = embedded('pgsql');
    EmbeddedPdo::$lockTimeouts = 1;
    $published = 0;

    [$failures] = runOnReal($real, [function (): void {
        DB::connection('embedded')->beginTransaction();
        DB::connection('embedded')->insert('insert into items (id) values (1)');
        DB::connection('embedded')->select('select * from items where id = ? /*for update*/', [1]);
        DB::connection('embedded')->commit();
    }, fn () => DB::connection('embedded')->select('select 1')], atCommit: function () use (&$published): void {
        $published++;
    });

    expect($failures)->toBe([])->and(EmbeddedPdo::$lockTimeouts)->toBe(0)->and($published)->toBe(1);
});
