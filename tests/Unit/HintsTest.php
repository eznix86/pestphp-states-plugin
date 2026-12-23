<?php

declare(strict_types=1);

use Eznix86\PestStates\Report\Hints;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Query;
use Eznix86\PestStates\Result\QueryType;
use Eznix86\PestStates\Result\Step;

function raceHint(Query ...$queries): ?string
{
    return Hints::for(new Failure(FailureKind::RuleBroken, [new Step('renew', [], times: 2, queries: array_values($queries))]));
}

it('names the table both requests read and one wrote, not the first table both read', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'subscriptions'),
        new Query(2, QueryType::Select, table: 'subscriptions'),
        new Query(1, QueryType::Select, table: 'room_stocks'),
        new Query(2, QueryType::Select, table: 'room_stocks'),
        new Query(1, QueryType::Update, table: 'room_stocks'),
        new Query(2, QueryType::Update, table: 'room_stocks'),
    ))->toBe('Both requests read room_stocks, and one wrote it after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().');
});

it('names every table that both requests read and one wrote', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(1, QueryType::Select, table: 'room_stocks'),
        new Query(2, QueryType::Select, table: 'room_stocks'),
        new Query(1, QueryType::Update, table: 'orders'),
        new Query(2, QueryType::Update, table: 'room_stocks'),
    ))->toBe('Both requests read orders, room_stocks, and one wrote them after the other had read, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().');
});

it('gives no lock hint when no table was read by both and written after the other read', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders'),
        new Query(1, QueryType::Update, table: 'orders'),
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Select, table: 'subscriptions'),
        new Query(1, QueryType::Update, table: 'subscriptions'),
    ))->toBeNull();
});

it('gives no lock hint when a request writes a table the other never read', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(1, QueryType::Update, table: 'bookings'),
    ))->toBeNull();
});

it('gives no lock hint when the reads are locked', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders', locked: true),
        new Query(2, QueryType::Select, table: 'orders', locked: true),
        new Query(1, QueryType::Update, table: 'orders'),
        new Query(2, QueryType::Update, table: 'orders'),
    ))->toBeNull();
});

it('gives no lock hint when a request wrote a table it never read itself', function () {
    expect(raceHint(
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(1, QueryType::Update, table: 'orders'),
    ))->toBeNull();
});

it('counts the first read of a request, not a later one', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Update, table: 'orders'),
        new Query(1, QueryType::Select, table: 'orders'),
    ))->toStartWith('Both requests read orders,');
});

it('names a table once when both requests write it', function () {
    expect(raceHint(
        new Query(1, QueryType::Select, table: 'orders'),
        new Query(2, QueryType::Select, table: 'orders'),
        new Query(1, QueryType::Update, table: 'orders'),
        new Query(2, QueryType::Update, table: 'orders'),
    ))->toStartWith('Both requests read orders, and one wrote it');
});
