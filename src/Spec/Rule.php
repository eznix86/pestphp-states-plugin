<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

use Closure;
use ReflectionFunction;

final readonly class Rule
{
    public function __construct(
        public RuleKind $kind,
        public ?Closure $check = null,
        public ?Closure $when = null,
        public bool $negated = false,
    ) {}

    public function arity(): int
    {
        return $this->check instanceof Closure ? (new ReflectionFunction($this->check))->getNumberOfParameters() : 0;
    }

    public function isLiveness(): bool
    {
        return $this->kind->isLiveness();
    }

    public function isBeforeAfter(): bool
    {
        return $this->kind === RuleKind::EveryStep || ($this->kind === RuleKind::Never && $this->arity() >= 2);
    }
}
