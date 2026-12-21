<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use Eznix86\PestStates\Database\Isolation;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use ReflectionProperty;

final class Scope implements Isolation
{
    private const array REGISTRY = ['instances', 'bindings', 'resolved', 'aliases', 'abstractAliases', 'extenders'];

    /**
     * @var array<string, ReflectionProperty>
     */
    private readonly array $properties;

    /**
     * @var array<string, mixed>
     */
    private readonly array $main;

    /**
     * @var array<string, mixed>
     */
    private readonly array $base;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $requests = [];

    private ?int $current = null;

    /**
     * @param  array<array-key, mixed>  $instances
     */
    public function __construct(
        private readonly Container $app,
        array $instances,
        private readonly SharedState $state,
    ) {
        $this->properties = array_map(fn (string $name): ReflectionProperty => new ReflectionProperty(Container::class, $name), array_combine(self::REGISTRY, self::REGISTRY));
        $this->main = $this->capture();
        $this->base = ['instances' => $instances] + $this->main;
    }

    public function enter(int $id): void
    {
        $this->save();
        $this->current = $id;
        $this->install($this->requests[$id] ?? $this->fresh());
    }

    public function leave(): void
    {
        $this->save();
        $this->current = null;
        $this->install($this->main);
    }

    public function shared(): string
    {
        return $this->state->fingerprint();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(int $id, Closure $callback): mixed
    {
        $this->enter($id);

        try {
            return $callback();
        } finally {
            $this->leave();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fresh(): array
    {
        $instances = array_map(
            fn (mixed $instance): mixed => is_object($instance) && Statics::owned($instance) ? Clones::of($instance) : $instance,
            $this->base['instances'],
        );

        return ['instances' => $instances] + $this->base;
    }

    private function save(): void
    {
        if ($this->current !== null) {
            $this->requests[$this->current] = $this->capture();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(): array
    {
        return array_map(fn (ReflectionProperty $property): mixed => $property->getValue($this->app), $this->properties);
    }

    /**
     * @param  array<string, mixed>  $registry
     */
    private function install(array $registry): void
    {
        foreach ($this->properties as $name => $property) {
            $property->setValue($this->app, $registry[$name]);
        }

        Facade::clearResolvedInstances();
    }
}
