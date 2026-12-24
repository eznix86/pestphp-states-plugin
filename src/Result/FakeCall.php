<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

use Eznix86\PestStates\Store\Snapshot;
use Eznix86\PestStates\Support\Name;
use Throwable;

final readonly class FakeCall
{
    /**
     * @param  class-string  $class
     * @param  list<mixed>  $arguments
     */
    public function __construct(
        public string $class,
        public string $method,
        public array $arguments,
        public mixed $outcome,
        public string $file,
        public int $line,
    ) {}

    public function threw(): bool
    {
        return $this->outcome instanceof Throwable;
    }

    public function outcomeKey(): string
    {
        return $this->outcome instanceof Throwable ? $this->outcome::class : (new Snapshot)->fingerprint((object) ['outcome' => $this->outcome]);
    }

    public function label(): string
    {
        return Name::short($this->class).'::'.$this->method;
    }
}
