<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

final readonly class Autowire
{
    /**
     * @param  array<class-string, object>  $fakes
     */
    public function __construct(private array $fakes) {}

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $given
     * @return list<mixed>
     */
    public function arguments(string $class, array $given): array
    {
        $constructor = (new ReflectionClass($class))->getConstructor();
        $arguments = [];

        foreach ($constructor?->getParameters() ?? [] as $position => $parameter) {
            if (array_key_exists($position, $given)) {
                $arguments[] = $given[$position];
            } elseif (array_key_exists($parameter->getName(), $given)) {
                $arguments[] = $given[$parameter->getName()];
            } else {
                $arguments[] = $this->resolve($class, $parameter);
            }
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
            foreach ($this->fakes as $class => $fake) {
                if (is_a($class, $type->getName(), true)) {
                    return $fake;
                }
            }

            $name = $type->getName();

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
