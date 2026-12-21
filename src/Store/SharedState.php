<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store as Session;
use Mockery\LegacyMockInterface;
use ReflectionClass;
use ReflectionProperty;

final class SharedState
{
    /**
     * @var list<ReflectionProperty>
     */
    private static array $statics = [];

    private static int $known = 0;

    /**
     * @var array<array-key, object>
     */
    private readonly array $singletons;

    private readonly Snapshot $snapshot;

    private readonly mixed $caches;

    private readonly mixed $sessions;

    /**
     * @param  array<array-key, mixed>  $instances
     */
    public function __construct(array $instances, private readonly Touches $touches = new Touches)
    {
        $this->caches = $instances['cache'] ?? null;
        $this->sessions = $instances['session'] ?? null;
        $this->singletons = array_filter($instances, fn (mixed $instance): bool => is_object($instance) && self::owned(new ReflectionClass($instance)));
        $this->snapshot = new Snapshot;
    }

    public function fingerprint(): string
    {
        self::discover();

        $statics = [];

        foreach (self::$statics as $property) {
            if ($property->isInitialized() && ! self::untouched($property)) {
                $statics[$property->class][$property->name] = $property->getValue();
            }
        }

        return $this->snapshot->fingerprint((object) [
            'statics' => $statics,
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

    private static function untouched(ReflectionProperty $property): bool
    {
        return $property->hasDefaultValue() && $property->getValue() === $property->getDefaultValue();
    }

    private static function discover(): void
    {
        $classes = get_declared_classes();

        foreach (array_slice($classes, self::$known) as $name) {
            $class = new ReflectionClass($name);

            if (! self::owned($class)) {
                continue;
            }

            foreach ($class->getProperties(ReflectionProperty::IS_STATIC) as $property) {
                if ($property->class === $class->name) {
                    self::$statics[] = $property;
                }
            }
        }

        self::$known = count($classes);
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function owned(ReflectionClass $class): bool
    {
        $file = $class->getFileName();

        return $file !== false
            && ! str_contains($file, "eval()'d")
            && ! str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)
            && ! str_starts_with($file, dirname(__DIR__).DIRECTORY_SEPARATOR)
            && ! $class->implementsInterface(LegacyMockInterface::class);
    }
}
