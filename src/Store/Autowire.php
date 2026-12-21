<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

final readonly class Autowire
{
    /**
     * @param  Closure(string): ?object  $resolve
     */
    public function __construct(private Closure $resolve) {}

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $given
     * @return list<mixed>
     */
    public function arguments(string $class, array $given): array
    {
        $arguments = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $position => $parameter) {
            $arguments[] = match (true) {
                array_key_exists($position, $given) => $given[$position],
                array_key_exists($parameter->getName(), $given) => $given[$parameter->getName()],
                default => $this->resolve($class, $parameter),
            };
        }

        return $arguments;
    }

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $given
     */
    public function make(string $class, array $given = []): object
    {
        return new $class(...$this->arguments($class, $given));
    }

    /**
     * @param  class-string  $owner
     */
    private function resolve(string $owner, ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            $name = $type->getName();
            $service = ($this->resolve)($name);

            if ($service !== null) {
                return $service;
            }

            if (class_exists($name) && (new ReflectionClass($name))->isInstantiable()) {
                return $this->make($name);
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($type?->allowsNull() === true) {
            return null;
        }

        throw new InvalidArgumentException(sprintf('Cannot build [%s]: no value for constructor parameter $%s. Pass it with with(), or fake its type.', $owner, $parameter->getName()));
    }
}
