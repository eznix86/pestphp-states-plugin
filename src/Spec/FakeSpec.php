<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Spec;

final class FakeSpec
{
    /**
     * @var list<FakeMethod>
     */
    public array $methods = [];

    /**
     * @param  class-string  $class
     */
    public function __construct(public readonly string $class) {}

    public function shouldReceive(string $method): FakeMethod
    {
        return $this->methods[] = new FakeMethod($method, $this);
    }
}
