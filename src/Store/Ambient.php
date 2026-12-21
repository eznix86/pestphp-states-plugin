<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Spec;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use LogicException;
use ReflectionProperty;

final class Ambient
{
    private ?Application $app = null;

    /**
     * @var array<array-key, mixed>
     */
    private array $instances = [];

    /**
     * @var array<array-key, mixed>
     */
    private array $scoped = [];

    private ?SharedState $shared = null;

    private ?Rewind $rewind = null;

    private ?Statics $statics = null;

    private bool $watching = false;

    private readonly Touches $touches;

    public function __construct()
    {
        $this->touches = new Touches;
    }

    public function save(): void
    {
        $this->statics = Statics::save();
    }

    public function capture(Application $app): void
    {
        $this->app = $app;
        $this->instances = $this->containerInstances($app);
    }

    public function wire(Spec $spec): void
    {
        $app = $this->app ?? throw new LogicException('The ambient state was not captured.');
        $app->loadDeferredProviders();

        foreach (['cache', 'session'] as $abstract) {
            if ($app->bound($abstract)) {
                $app->make($abstract);
            }
        }

        if (! $this->watching && array_any($spec->calls, fn (CallSpec $call): bool => $call->concurrent > 1)) {
            $this->watching = true;
            $app->make(Dispatcher::class)->listen('Illuminate\\Cache\\Events\\*', fn (): int => $this->touches->count++);
        }

        $this->scoped = $this->containerInstances($app);
        $this->shared = new SharedState($this->scoped, $this->touches);
        $this->rewind = new Rewind($this->shared->tracked());
    }

    public function scope(): Scope
    {
        $app = $this->app ?? throw new LogicException('The ambient state was not captured.');

        return new Scope($app, $this->scoped, new SharedState($this->scoped, $this->touches));
    }

    public function fingerprint(): string
    {
        return $this->shared?->fingerprint() ?? '';
    }

    public function restore(): void
    {
        if ($this->app instanceof Application && $this->instances !== []) {
            (new ReflectionProperty(Container::class, 'instances'))->setValue($this->app, $this->instances);
            Facade::clearResolvedInstances();
        }

        $this->instances = [];
        $this->scoped = [];
        $this->shared = null;
        $this->rewind?->restore();
        $this->rewind = null;
        $this->statics?->restore();
        $this->statics = null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function containerInstances(Application $app): array
    {
        $instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($app);

        return is_array($instances) ? $instances : [];
    }
}
