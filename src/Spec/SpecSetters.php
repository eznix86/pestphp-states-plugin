<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

use Closure;
use Eznix86\PestStates\Database\RealConnections;
use Eznix86\PestStates\Laravel;
use LogicException;
use Throwable;

trait SpecSetters
{
    private ?Closure $pendingWhen = null;

    public function watching(string ...$tables): self
    {
        array_push($this->spec->watching, ...array_values($tables));

        return $this;
    }

    public function onConnection(string $name): self
    {
        if (Laravel::active()) {
            RealConnections::assertSupported(Laravel::app(), $name);
        }

        $this->spec->connection = $name;

        return $this;
    }

    public function withQueue(): self
    {
        $this->spec->queue = true;

        return $this;
    }

    public function mayCrash(): self
    {
        $this->spec->mayCrash = true;

        return $this;
    }

    public function mayThrow(string ...$classes): self
    {
        foreach ($classes as $class) {
            if (! is_a($class, Throwable::class, true)) {
                throw new LogicException(sprintf('mayThrow() takes exception classes, [%s] is not one.', $class));
            }

            $this->spec->mayThrow[] = $class;
        }

        return $this;
    }

    public function whenever(Closure $condition): self
    {
        $this->pendingWhen = $condition;

        return $this;
    }

    public function toEndUp(Closure $check): self
    {
        $this->spec->rules[] = new Rule(RuleKind::EndUp, $check, $this->pendingWhen);
        $this->pendingWhen = null;

        return $this;
    }

    public function toEventually(Closure $check): self
    {
        $this->spec->rules[] = new Rule(RuleKind::Eventually, $check, $this->pendingWhen);
        $this->pendingWhen = null;

        return $this;
    }

    public function toAlwaysEventually(Closure $check): self
    {
        return $this->unconditional(RuleKind::AlwaysEventually, $check);
    }

    public function toEventuallyAlways(Closure $check): self
    {
        return $this->unconditional(RuleKind::EventuallyAlways, $check);
    }

    private function unconditional(RuleKind $kind, Closure $check): self
    {
        if ($this->pendingWhen instanceof Closure) {
            throw new LogicException(sprintf('whenever() takes toEndUp() or toEventually(), not %s().', $kind->value));
        }

        $this->spec->rules[] = new Rule($kind, $check);

        return $this;
    }

    private function danglingWhen(): ?LogicException
    {
        return $this->pendingWhen instanceof Closure ? new LogicException('whenever() must be followed by toEndUp() or toEventually().') : null;
    }

    private function assertNoDanglingWhen(): void
    {
        $dangling = $this->danglingWhen();

        if ($dangling instanceof LogicException) {
            throw $dangling;
        }
    }
}
