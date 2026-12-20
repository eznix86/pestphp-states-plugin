<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

use InvalidArgumentException;

final class FakeMethod
{
    /**
     * @var list<mixed>
     */
    public array $outcomes = [];

    public function __construct(
        public readonly string $name,
        private readonly ?FakeSpec $owner = null,
    ) {}

    public function mayReturn(mixed ...$outcomes): FakeSpec|self
    {
        if ($outcomes === []) {
            throw new InvalidArgumentException(sprintf('mayReturn() on [%s] needs at least one outcome.', $this->name));
        }

        $this->outcomes = array_values($outcomes);

        return $this->owner ?? $this;
    }
}
