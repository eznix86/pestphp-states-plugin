<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store as Session;
use ReflectionProperty;

final readonly class SharedState
{
    /**
     * @var array<array-key, object>
     */
    private array $singletons;

    private Snapshot $snapshot;

    private mixed $caches;

    private mixed $sessions;

    /**
     * @param  array<array-key, mixed>  $instances
     */
    public function __construct(array $instances, private Touches $touches = new Touches)
    {
        $this->caches = $instances['cache'] ?? null;
        $this->sessions = $instances['session'] ?? null;
        $this->singletons = array_filter($instances, fn (mixed $instance): bool => is_object($instance) && Statics::owned($instance));
        $this->snapshot = new Snapshot;
    }

    public function fingerprint(): string
    {
        return $this->snapshot->fingerprint((object) [
            'statics' => Statics::values(),
            'singletons' => $this->singletons,
            'stores' => $this->inMemory(),
            'touches' => $this->touches->count,
        ]);
    }

    /**
     * @return list<object>
     */
    public function tracked(): array
    {
        $objects = array_values($this->singletons);

        foreach ([$this->caches, $this->sessions] as $manager) {
            if (is_object($manager)) {
                $objects[] = $manager;
            }
        }

        foreach ($this->inMemory() as $stores) {
            foreach ($stores as $store) {
                $objects[] = $store;

                if ($store instanceof Session) {
                    $objects[] = $store->getHandler();
                }
            }
        }

        return $objects;
    }

    /**
     * @return array<string, array<array-key, object>>
     */
    private function inMemory(): array
    {
        $stores = ['cache' => [], 'session' => []];

        if ($this->caches instanceof CacheManager) {
            $resolved = (new ReflectionProperty(CacheManager::class, 'stores'))->getValue($this->caches);

            foreach (is_array($resolved) ? $resolved : [] as $name => $repository) {
                $store = $repository instanceof Repository ? $repository->getStore() : null;

                if ($store instanceof ArrayStore) {
                    $stores['cache'][$name] = $store;
                }
            }
        }

        if ($this->sessions instanceof SessionManager) {
            foreach ($this->sessions->getDrivers() as $name => $driver) {
                if ($driver instanceof Session) {
                    $stores['session'][$name] = $driver;
                }
            }
        }

        return $stores;
    }
}
