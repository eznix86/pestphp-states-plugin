<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Snapshot;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

enum Level: string
{
    case High = 'high';
}

final class Holder
{
    public Level $level = Level::High;

    public DateTimeImmutable $at;

    public ?Counter $counter = null;

    public Closure $callback;

    public function __construct(public int $id = 1)
    {
        $this->at = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $this->callback = fn () => 1;
    }
}

it('gives equal objects the same fingerprint and different state another', function () {
    $snapshot = new Snapshot;

    expect($snapshot->fingerprint(new Wallet(5)))->toBe($snapshot->fingerprint(new Wallet(5)))
        ->and($snapshot->fingerprint(new Wallet(5)))->not->toBe($snapshot->fingerprint(new Wallet(6)));
});

it('leaves ignored fields out of the fingerprint and the display', function () {
    $snapshot = new Snapshot(['balance']);

    expect($snapshot->fingerprint(new Wallet(5)))->toBe($snapshot->fingerprint(new Wallet(6)))
        ->and($snapshot->display(new Wallet(5)))->toBe(['guarded' => 'false']);
});

it('shows fields as short text', function () {
    $holder = new Holder;
    $holder->counter = new Counter;

    expect((new Snapshot)->display($holder))->toBe([
        'level' => Level::class.'::High',
        'at' => '2026-01-01T00:00:00+00:00',
        'counter' => Counter::class,
        'callback' => 'closure',
        'id' => '1',
    ]);
});

it('looks into nested objects for the fingerprint', function () {
    $a = new Holder;
    $a->counter = new Counter;
    $b = new Holder;
    $b->counter = new Counter;
    $b->counter->increment();

    expect((new Snapshot)->fingerprint($a))->not->toBe((new Snapshot)->fingerprint($b));
});

it('tells an int from a float and a string in the fingerprint', function () {
    $snapshot = new Snapshot;
    $int = new class
    {
        public mixed $value = 1;
    };
    $float = new class
    {
        public mixed $value = 1.0;
    };

    expect($snapshot->fingerprint($int))->not->toBe($snapshot->fingerprint($float))
        ->and($snapshot->short('a long text that goes past the limit'))->toBe("'a long text that goes...'")
        ->and($snapshot->short(['a' => 1, 'b' => [true, null]]))->toBe("['a' => 1, 'b' => [true, null]]");
});
