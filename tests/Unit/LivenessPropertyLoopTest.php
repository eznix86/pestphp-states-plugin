<?php

declare(strict_types=1);

use Eznix86\PestStates\Liveness\Holds;
use Eznix86\PestStates\Liveness\Property;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;

it('splits the states of a lasso into a prefix and a loop that ends before the closing state', function (string $states, int $loop, bool $violated) {
    $holds = array_map(fn (string $symbol): Holds => new Holds(false, $symbol === 'q'), str_split($states));
    $property = new Property(0, new Rule(RuleKind::Eventually, fn () => true, null));

    expect($property->violatedBy($holds, $loop))->toBe($violated);
})->with([
    'the closing state is not part of the loop' => ['..q', 0, true],
    'a loop of one state before the closing state' => ['..q', 1, true],
    'the first state belongs to the prefix' => ['q..', 1, false],
    'a loop that starts after the first state' => ['.q..', 2, false],
]);
