<?php

declare(strict_types=1);

use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Tests\Fixtures\Basket;
use Eznix86\PestStates\Tests\Fixtures\Checkout;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\Vault;
use Eznix86\PestStates\Tests\Fixtures\VisitCounter;

function countNeverDrops(): Closure
{
    return fn () => expect(VisitCounter::class)
        ->canReceive('visit')
        ->canReceive('reset')
        ->maxSteps(3)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count);
}

it('fails on the shortest path and marks the step that broke the rule', function () {
    $message = explorationFailure(countNeverDrops());

    expect($message)
        ->toContain('onEveryStep broken, after 2 steps')
        ->toContain('Rule broken: onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count)')
        ->toMatch('/2  reset\(\)\s+count: 1 -> 0\s+<- this step/')
        ->toMatch('/1  visit\(\)\s+count: 1\n/')
        ->toContain('tests/Fixtures/VisitCounter.php:');
});

it('passes when no call can break the rule', function () {
    expect(VisitCounter::class)
        ->canReceive('visit')
        ->maxSteps(3)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count);
});

it('catches a step into a state that was already explored', function () {
    $edges = [];

    $message = explorationFailure(function () use (&$edges) {
        expect(VisitCounter::class)
            ->canReceive('visit')
            ->canReceive('reset')
            ->maxSteps(3)
            ->onEveryStep(function (VisitCounter $before, VisitCounter $after) use (&$edges) {
                $edges[] = $before->count.'>'.$after->count;

                return $after->count >= $before->count;
            });
    });

    expect($message)->toContain('after 2 steps')->and($edges)->toContain('1>0');
});

it('checks every step of a path that stops by itself', function () {
    $edges = [];

    expect(VisitCounter::class)
        ->canReceive('visit')->twice()
        ->onEveryStep(function (VisitCounter $before, VisitCounter $after) use (&$edges) {
            $edges[] = $before->count.'>'.$after->count;

            return true;
        });

    expect(array_values(array_unique($edges)))->toBe(['0>1', '1>2']);
});

it('gives the rule a before that the call did not change', function () {
    $seen = [];

    expect(Basket::class)
        ->canReceive('add')->twice()
        ->onEveryStep(function (Basket $before, Basket $after) use (&$seen) {
            $seen[] = [$before->tally->total, count($before->items), $after->tally->total, count($after->items)];

            return $after->tally->total === $before->tally->total + 1 && count($after->items) === count($before->items) + 1;
        });

    expect(array_values(array_unique($seen, SORT_REGULAR)))->toBe([[0, 0, 1, 1], [1, 1, 2, 2]]);
});

it('checks a step whose call threw an exception listed in mayThrow', function () {
    $message = explorationFailure(fn () => expect(Vault::class)
        ->canReceive('open')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (Vault $before, Vault $after) => $after->attempts() === $before->attempts()));

    expect($message)->toContain('onEveryStep broken, after 1 step')->toMatch('/1  open\(\)\s+attempts: 0 -> 1\s+<- this step/');

    expect(Vault::class)
        ->canReceive('open')
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (Vault $before, Vault $after) => $after->attempts() >= $before->attempts());
});

it('combines several step rules and other rules', function () {
    $message = explorationFailure(fn () => expect(VisitCounter::class)
        ->canReceive('visit')
        ->canReceive('reset')
        ->maxSteps(3)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count <= $before->count + 1)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count)
        ->toNever(fn (VisitCounter $c) => $c->count > 5));

    expect($message)->toContain('onEveryStep broken')->toContain('$after->count >= $before->count');

    $other = explorationFailure(fn () => expect(VisitCounter::class)
        ->canReceive('visit')
        ->maxSteps(3)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count)
        ->toNever(fn (VisitCounter $c) => $c->count >= 2));

    expect($other)->toContain('toNever broken, after 2 steps');
});

it('checks a step rule that comes after a rule of another kind', function () {
    $message = explorationFailure(fn () => expect(VisitCounter::class)
        ->canReceive('visit')
        ->canReceive('reset')
        ->maxSteps(3)
        ->toNever(fn (VisitCounter $c) => $c->count > 5)
        ->toEndUp(fn (VisitCounter $c) => true)
        ->onEveryStep(fn (VisitCounter $before, VisitCounter $after) => $after->count >= $before->count));

    expect($message)->toContain('onEveryStep broken, after 2 steps');
});

it('points at the line where the call reached its fake', function () {
    $message = explorationFailure(fn () => expect(Checkout::class)
        ->fake(PaymentGateway::class, fn ($fake) => $fake->shouldReceive('charge')->mayReturn('ok'))
        ->canReceive('pay')->with([100])->once()
        ->mayThrow(NotAllowed::class)
        ->onEveryStep(fn (Checkout $before, Checkout $after) => $before->chargeCount() === $after->chargeCount()));

    expect($message)->toContain('onEveryStep broken, after 1 step')->toContain('tests/Fixtures/Checkout.php:85');
});

it('refuses a rule that does not take the subject before and after', function () {
    expect(fn () => expect(VisitCounter::class)->canReceive('visit')->onEveryStep(fn (VisitCounter $c) => true))
        ->toThrow(LogicException::class, 'onEveryStep() takes a closure with two parameters');
});

it('is checked in a random run too', function () {
    Settings::$random = true;
    Settings::$seed = 7;

    expect(explorationFailure(countNeverDrops()))->toContain('onEveryStep broken')->toContain('<- this step');
});

it('fails with the class name when the subject cannot be copied for the state before a step', function () {
    $subject = new class
    {
        public mixed $generator = null;

        public int $count = 0;

        public function visit(): void
        {
            $this->count++;
        }
    };
    $subject->generator = (fn () => yield 1)();

    expect(fn () => expect($subject)
        ->canReceive('visit')
        ->onEveryStep(fn (object $before, object $after) => true))
        ->toThrow(LogicException::class, 'Generator');
});
