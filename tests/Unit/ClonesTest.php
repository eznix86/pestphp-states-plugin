<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Clones;
use Eznix86\PestStates\Tests\Fixtures\Counter;

final class Nested
{
    public Counter $counter;

    public mixed $generator = null;

    public function __construct()
    {
        $this->counter = new Counter;
    }
}

final class Guarded
{
    public function __construct(public readonly WithClosure $inner) {}
}

final class WithClosure
{
    public Counter $counter;

    public Closure $callback;

    public function __construct()
    {
        $this->counter = new Counter;
        $this->callback = fn () => 1;
    }
}

it('copies nested objects too', function () {
    $original = new Nested;
    $copy = Clones::of($original);
    $copy->counter->increment();

    expect($copy)->not->toBe($original)
        ->and($original->counter->count())->toBe(0)
        ->and($copy->counter->count())->toBe(1);
});

it('falls back to a shallow clone when the object cannot be serialized', function () {
    $original = new WithClosure;
    $copy = Clones::of($original);

    expect($copy)->not->toBe($original)
        ->and($copy->callback)->toBe($original->callback)
        ->and($copy->counter)->toBe($original->counter);
});

it('copies a value that is an array holding objects, and keeps a value it cannot serialize', function () {
    $counter = new Counter;
    $copy = Clones::value(['counter' => $counter, 'n' => 1]);
    $callback = fn () => 1;

    expect($copy['counter'])->not->toBe($counter)
        ->and($copy['n'])->toBe(1)
        ->and(Clones::value($callback))->toBe($callback)
        ->and(Clones::value(null))->toBeNull();
});

it('copies the state before a step around a closure it cannot serialize', function () {
    $original = new WithClosure;
    $copy = Clones::deep($original);
    $copy->counter->increment();

    expect($copy)->not->toBe($original)
        ->and($original->counter->count())->toBe(0)
        ->and($copy->callback)->toBe($original->callback);
});

it('copies nested objects for the state before a step', function () {
    $original = new Nested;
    $copy = Clones::deep($original);
    $copy->counter->increment();

    expect($original->counter->count())->toBe(0);
});

it('copies a readonly property that holds an object when the object cannot be serialized', function () {
    $original = new Guarded(new WithClosure);
    $copy = Clones::deep($original);
    $copy->inner->counter->increment();

    expect($original->inner->counter->count())->toBe(0);
});

it('refuses to copy for the state before a step when part of the object cannot be copied', function () {
    $original = new Nested;
    $original->generator = (fn () => yield 1)();

    expect(fn () => Clones::deep($original))->toThrow(LogicException::class, 'Generator');
});
