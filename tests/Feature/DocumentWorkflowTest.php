<?php

declare(strict_types=1);

use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Document\Document;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

function document(bool $rejectsPublished = false, string ...$ignoring): Closure
{
    return fn () => expect(Document::class)
        ->with(rejectsPublished: $rejectsPublished)
        ->canReceive('edit')
        ->canReceive('submit')
        ->canReceive('approve')
        ->canReceive('publish')
        ->canReceive('reject')
        ->mayThrow(NotAllowed::class)
        ->ignoring(...$ignoring)
        ->maxSteps(5);
}

function neverBackToDraft(): Closure
{
    return fn (Document $before, Document $after) => $before->status() === 'published' && $after->status() === 'draft';
}

it('finds the shortest path that sends a published document back to draft', function () {
    $message = explorationFailure(fn () => document(rejectsPublished: true)()->toNever(neverBackToDraft()));

    expect($message)
        ->toContain('toNever broken, after 4 steps')
        ->toContain('2  approve()')
        ->toContain('3  publish()')
        ->toContain('4  reject()')
        ->toContain("status: 'draft'");
});

it('keeps a published document published when reject() refuses it', function () {
    document()()->toNever(neverBackToDraft());
});

it('calls a published document a stall until it is named as the end', function () {
    expect(explorationFailure(fn () => document()()->toNeverStall()))->toContain('toNeverStall: stuck');

    document()()->toNeverStall(unless: fn (Document $document) => $document->status() === 'published');
});

it('does not count the revision counter as state when it is ignored', function () {
    $states = function (string ...$ignoring): int {
        document(false, ...$ignoring)()->toNever(fn () => false);
        $entries = Stats::all();

        return $entries[array_key_last($entries)]['states'];
    };

    expect($states('revisions'))->toBeLessThan($states());
});

it('finds a published document that does not end published with whenever()->toEndUp()', function () {
    $endsPublished = fn (Document $document) => $document->status() === 'published';
    $whenPublished = fn (Closure $exploration) => fn () => $exploration()
        ->whenever(fn (Document $document) => $document->status() === 'published')
        ->toEndUp($endsPublished);

    expect(explorationFailure($whenPublished(document(rejectsPublished: true))))
        ->toContain('toEndUp not true at the end of a path')
        ->toContain('reject()')
        ->toContain("status: 'draft'");

    $whenPublished(document())();
});
