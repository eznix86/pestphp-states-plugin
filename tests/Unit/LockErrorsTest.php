<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\LockErrors;
use Illuminate\Database\QueryException;

function databaseError(string $state, int $code): QueryException
{
    $pdo = new PDOException('failed');
    $pdo->errorInfo = [$state, $code, 'failed'];

    return new QueryException('testing', 'select 1', [], $pdo);
}

it('tells a lock wait timeout from a deadlock, on MySQL and on PostgreSQL', function (string $state, int $code, bool $timedOut, bool $deadlocked) {
    $error = databaseError($state, $code);

    expect(LockErrors::timedOut($error))->toBe($timedOut)->and(LockErrors::deadlocked($error))->toBe($deadlocked);
})->with([
    'mysql lock wait timeout' => ['HY000', 1205, true, false],
    'mysql deadlock' => ['40001', 1213, false, true],
    'postgres lock not available' => ['55P03', 7, true, false],
    'postgres deadlock detected' => ['40P01', 7, false, true],
    'unique violation' => ['23000', 1062, false, false],
]);

it('reads the error of a statement that went straight to PDO', function () {
    $pdo = new PDOException('failed');
    $pdo->errorInfo = ['55P03', 7, 'failed'];

    expect(LockErrors::timedOut($pdo))->toBeTrue();
});

it('does not read a plain exception as a lock error', function () {
    expect(LockErrors::timedOut(new RuntimeException('x')))->toBeFalse()->and(LockErrors::deadlocked(new RuntimeException('x')))->toBeFalse();
});
