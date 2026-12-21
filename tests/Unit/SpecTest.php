<?php

declare(strict_types=1);

use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\Wallet;

it('names its subject by the short class name, for a class and for an instance', function () {
    expect((new Spec(Wallet::class))->subjectName())->toBe('Wallet')
        ->and((new Spec(new Wallet))->subjectName())->toBe('Wallet');
});

it('recognises a refusal by the exception classes it may throw', function () {
    $spec = new Spec(Wallet::class);
    $spec->mayThrow = [NotAllowed::class];

    expect($spec->isRefusal(new NotAllowed))->toBeTrue()
        ->and($spec->isRefusal(new RuntimeException))->toBeFalse();
});

it('finds the first rule of a kind', function () {
    $spec = new Spec(Wallet::class);
    $spec->rules = [new Rule(RuleKind::Never), $stall = new Rule(RuleKind::Stall), new Rule(RuleKind::Stall)];

    expect($spec->firstRule(RuleKind::Stall))->toBe($stall)
        ->and($spec->hasRule(RuleKind::Stall))->toBeTrue()
        ->and($spec->firstRule(RuleKind::EndUp))->toBeNull()
        ->and($spec->hasRule(RuleKind::EndUp))->toBeFalse();
});
