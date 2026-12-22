<?php

declare(strict_types=1);

use Eznix86\PestStates\Spec\Fairness;
use Eznix86\PestStates\Symmetry\Permutation;
use Eznix86\PestStates\Symmetry\Rebuilt;

class Seat
{
    public function __construct(public readonly string $guest, private readonly array $notes = [], public ?Seat $next = null) {}

    public function notes(): array
    {
        return $this->notes;
    }
}

function swapped(object $subject): object
{
    return Rebuilt::of($subject, new Permutation([['a', 'b'], ['b', 'a']]));
}

it('swaps the values and keys of a subject without calling its constructor', function () {
    $seat = swapped(new Seat('a', ['a' => 'b', 'b' => 'c']));

    expect($seat->guest)->toBe('b')->and($seat->notes())->toBe(['b' => 'a', 'a' => 'c']);
});

it('leaves the subject it was given as it is', function () {
    $original = new Seat('a');
    swapped($original);

    expect($original->guest)->toBe('a');
});

it('swaps the objects inside a subject, and keeps a loop a loop', function () {
    $first = new Seat('a');
    $second = new Seat('b', next: $first);
    $first->next = $second;
    $copy = swapped($first);

    expect($copy->guest)->toBe('b')->and($copy->next?->guest)->toBe('a')->and($copy->next?->next)->toBe($copy);
});

it('keeps an object that is not part of the state', function (object $kept) {
    $seat = swapped(new Seat('a', [$kept]));

    expect($seat->notes()[0])->toBe($kept);
})->with([
    'an enum' => [Fairness::Weak],
    'a date' => [new DateTimeImmutable('2026-01-01')],
    'a fake' => [Mockery::mock(stdClass::class)],
]);

it('keeps a closure', function () {
    $closure = fn () => 'a';

    expect(swapped(new Seat('a', [$closure]))->notes()[0])->toBe($closure);
});

it('swaps the properties a parent class holds', function () {
    $child = new class('a') extends Seat {};

    expect(swapped($child)->guest)->toBe('b');
});

it('leaves a property that was never set', function () {
    $subject = new class
    {
        public int $unset;

        public string $name = 'a';
    };

    expect(swapped($subject)->name)->toBe('b');
});

it('swaps an object held in an array', function () {
    $seat = swapped(new Seat('a', [new Seat('b')]));

    expect($seat->notes()[0]->guest)->toBe('a');
});

it('swaps a private property of a parent class', function () {
    $child = new class('a', ['a' => 'b']) extends Seat {};

    expect(swapped($child)->notes())->toBe(['b' => 'a']);
});
