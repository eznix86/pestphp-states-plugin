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
    private readonly ReflectionProperty $instances;

    /**
     * @var array<array-key, mixed>
     */
    private readonly array $main;

    /**
     * @var array<int, array<array-key, mixed>>
     */
    private array $requests = [];

    private ?int $current = null;

    /**
     * @param  array<array-key, mixed>  $base
     */
    public function __construct(
        private readonly Container $app,
        private readonly array $base,
        private readonly SharedState $state,
    ) {
        $this->instances = new ReflectionProperty(Container::class, 'instances');
        $instances = $this->instances->getValue($this->app);
        $this->main = is_array($instances) ? $instances : [];
    }

    public function enter(int $id): void
    {
        $this->save();
        $this->current = $id;
        $this->install($this->requests[$id] ?? $this->base);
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

    private function save(): void
    {
        if ($this->current !== null) {
            $instances = $this->instances->getValue($this->app);
            $this->requests[$this->current] = is_array($instances) ? $instances : [];
        }
    }

    /**
     * @param  array<array-key, mixed>  $instances
     */
    private function install(array $instances): void
    {
        $this->instances->setValue($this->app, $instances);
        Facade::clearResolvedInstances();
    }
}
