<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Lock;
use Eznix86\PestStates\Database\Locks;
use Eznix86\PestStates\Database\Statement;
use Eznix86\PestStates\Result\QueryType;

it('reads the lock marker the SQLite grammar leaves in a select', function (string $sql, ?bool $exclusive) {
    expect(Statement::parse($sql, [1])->exclusiveLock)->toBe($exclusive);
})->with([
    'for update' => ['select * from "products" where "id" = ? limit 1 /*for update*/', true],
    'for share' => ['select * from "products" where "id" = ? limit 1 /*for share*/', false],
    'mysql for update' => ['select * from `products` where `id` = ? limit 1 for update', true],
    'mysql share' => ['select * from `products` where `id` = ? lock in share mode', false],
    'postgres share' => ['select * from "products" where "id" = ? limit 1 for share', false],
    'postgres no key update' => ['select * from "products" where "id" = ? limit 1 for no key update', true],
    'postgres key share' => ['select * from "products" where "id" = ? limit 1 for key share', false],
    'mysql skip locked' => ['select * from `products` where `id` = ? limit 1 for update skip locked', true],
    'no lock' => ['select * from "products" where "id" = ? limit 1', null],
    'insert' => ['insert into "purchases" ("product_id") values (?)', null],
    'update writes' => ['update "products" set "stock" = ? where "id" = ?', true],
]);

it('takes the table and the rows from the where values', function () {
    $update = Statement::parse('update "products" set "stock" = ? where "products"."id" = ?', [0, 7]);

    expect($update->table)->toBe('products')
        ->and($update->type)->toBe(QueryType::Update)
        ->and($update->lock()?->rows)->toBe('["7"]')
        ->and(Statement::parse('delete from `carts`', [])->lock()?->rows)->toBe('*');
});

it('lets shared locks coexist and makes an exclusive lock wait for them', function () {
    $locks = new Locks;
    $shared = new Lock('products', '["1"]', false);
    $exclusive = new Lock('products', '["1"]', true);

    $locks->hold(1, $shared);

    expect($locks->blocks(2, $shared))->toBeFalse()
        ->and($locks->blocks(2, $exclusive))->toBeTrue()
        ->and($locks->blocks(1, $exclusive))->toBeFalse()
        ->and($locks->blocks(2, new Lock('products', '["2"]', true)))->toBeFalse()
        ->and($locks->blocks(2, new Lock('orders', '["1"]', true)))->toBeFalse();

    $locks->release(1);

    expect($locks->blocks(2, $exclusive))->toBeFalse();
});

it('reads the table whatever the quoting or schema prefix', function (string $sql, string $table) {
    expect(Statement::parse($sql, [1])->table)->toBe($table);
})->with([
    'sqlite' => ['update "products" set "stock" = ? where "id" = ?', 'products'],
    'mysql' => ['select * from `products` where `id` = ?', 'products'],
    'postgres schema' => ['select * from "public"."products" where "id" = ? for update', 'public.products'],
    'mysql schema' => ['insert into `app`.`products` (`stock`) values (?)', 'app.products'],
    'postgres insert' => ['insert into "purchases" ("product_id") values (?) returning "id"', 'purchases'],
]);

it('spots a statement that writes without being an insert, an update or a delete', function (string $sql, bool $untracked) {
    expect(Statement::parse($sql, [])->writesUntracked())->toBe($untracked);
})->with([
    'cte update' => ['with bumped as (select 1) update products set stock = stock + 1 where id = 1', true],
    'cte update with a schema' => ['WITH b AS (select 1) UPDATE public.products SET stock = 1', true],
    'cte insert' => ['with src as (select 1 as n) insert into products (stock) select n from src', true],
    'cte delete' => ["with gone as (select 1)\ndelete from products where id in (select * from gone)", true],
    'cte merge' => ['with src as (select 1) merge into products using src on true when matched then delete', true],
    'merge' => ['merge into products using src on true when matched then delete', true],
    'truncate' => ['truncate table products', true],
    'call' => ['call restock(1)', true],
    'cte select' => ['with seen as (select 1 as n) select n from seen', false],
    'cte select that locks' => ['with seen as (select id from products) select * from seen for update', false],
    'plain select' => ['select * from products', false],
    'plain update' => ['update products set stock = 1', false],
    'plain insert' => ['insert into products (stock) values (1)', false],
    'ddl' => ['create table extra (id integer)', false],
    'a name that only starts like a call' => ['callbacks_refresh()', false],
]);
