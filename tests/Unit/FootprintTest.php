<?php

declare(strict_types=1);

use Eznix86\PestStates\Database\Access;
use Eznix86\PestStates\Database\Footprint;
use Eznix86\PestStates\Database\Lock;

it('sees a whole table on either side as overlapping a row', function () {
    $row = new Access('products', '["1"]', false);
    $table = new Access('products', '*', false);

    expect($row->overlaps($table))->toBeTrue()
        ->and($table->overlaps($row))->toBeTrue()
        ->and($row->overlaps(new Access('products', '["2"]', false)))->toBeFalse()
        ->and($row->overlaps(new Access('purchases', '["1"]', false)))->toBeFalse();
});

it('conflicts only when one of two overlapping accesses writes', function () {
    $read = new Access('products', '*', false);
    $write = new Access('products', '*', true);

    expect($read->conflictsWith($read))->toBeFalse()
        ->and($read->conflictsWith($write))->toBeTrue()
        ->and($write->conflictsWith($read))->toBeTrue()
        ->and($write->conflictsWith(new Access('purchases', '*', true)))->toBeFalse();
});

it('never commutes with a statement it knows nothing about', function () {
    $known = new Footprint(new Access('products', '*', false));

    expect($known->commutesWith(Footprint::unknown()))->toBeFalse()
        ->and(Footprint::unknown()->commutesWith($known))->toBeFalse()
        ->and(Footprint::unknown()->commutesWith(Footprint::unknown()))->toBeFalse();
});

it('commutes when the accesses do not conflict', function () {
    $first = new Footprint(new Access('products', '["1"]', true));

    expect($first->commutesWith(new Footprint(new Access('products', '["2"]', true))))->toBeTrue()
        ->and($first->commutesWith(new Footprint(new Access('purchases', '*', true))))->toBeTrue()
        ->and($first->commutesWith(new Footprint(new Access('products', '["1"]', true))))->toBeFalse();
});

it('does not commute with a statement that reads a row the other has written and not committed', function () {
    $writer = new Footprint(new Access('purchases', '*', true), [new Access('products', '["1"]', true)]);
    $reader = new Footprint(new Access('products', '["1"]', false));

    expect($writer->commutesWith($reader))->toBeFalse()
        ->and($reader->commutesWith($writer))->toBeFalse()
        ->and($writer->commutesWith(new Footprint(new Access('products', '["2"]', false))))->toBeTrue();
});

it('does not commute when the locks conflict, even if the rows do not', function () {
    $held = new Footprint(new Access('products', '["1"]', false), [], new Lock('products', '["1"]', true));
    $shared = new Footprint(new Access('products', '["1"]', false), [], new Lock('products', '["1"]', false));

    expect($held->commutesWith($shared))->toBeFalse()
        ->and($shared->commutesWith(new Footprint(new Access('products', '["1"]', false), [], new Lock('products', '["1"]', false))))->toBeTrue()
        ->and($held->commutesWith(new Footprint(new Access('products', '["1"]', false))))->toBeTrue();
});
