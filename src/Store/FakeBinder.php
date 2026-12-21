<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Run;
use Eznix86\PestStates\Spec\FakeMethod;
use Mockery\MockInterface;

final readonly class FakeBinder
{
    public function __construct(private Run $run) {}

    /**
     * @param  class-string  $class
     * @param  list<FakeMethod>  $methods
     */
    public function bind(MockInterface $mock, string $class, array $methods): void
    {
        foreach ($methods as $method) {
            $name = $method->name;
            $outcomes = $method->outcomes;

            $mock->shouldReceive($name)->andReturnUsing(
                fn (mixed ...$arguments): mixed => $this->run->fake($class, $name, $outcomes, array_values($arguments))
            );
        }
    }
}
