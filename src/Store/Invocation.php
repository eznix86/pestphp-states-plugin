<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Support\MethodCall;
use Illuminate\Foundation\Application;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

final readonly class Invocation
{
    public function __construct(private Application $app) {}

    /**
     * @param  list<mixed>  $given
     * @return list<mixed>
     */
    public function arguments(object $target, string $method, array $given): array
    {
        if (! method_exists($target, $method)) {
            return $given;
        }

        $parameters = (new ReflectionMethod($target, $method))->getParameters();
        $services = [];

        foreach (array_slice($parameters, 0, max(0, count($parameters) - count($given))) as $parameter) {
            $type = $parameter->getType();

            if (! $type instanceof ReflectionNamedType || ! $this->resolvable($type->getName())) {
                break;
            }

            $services[] = $this->app->make($type->getName());
        }

        return [...$services, ...$given];
    }

    /**
     * @param  list<mixed>  $given
     */
    public function call(object $target, string $method, array $given): mixed
    {
        return MethodCall::invoke($target, $method, $this->arguments($target, $method, $given));
    }

    private function resolvable(string $name): bool
    {
        return $this->app->bound($name) || (class_exists($name) && (new ReflectionClass($name))->isInstantiable());
    }
}
