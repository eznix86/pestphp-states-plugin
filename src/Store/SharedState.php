<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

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

    /**
     * @param  array<array-key, mixed>  $instances
     */
    public function __construct(array $instances)
    {
        $this->singletons = array_filter($instances, fn (mixed $instance): bool => is_object($instance) && self::owned(new ReflectionClass($instance)));
        $this->snapshot = new Snapshot;
    }

    public function fingerprint(): string
    {
        self::discover();

        $values = [];

        foreach (self::$statics as $property) {
            if ($property->isInitialized() && ! self::untouched($property)) {
                $values[$property->class.'::$'.$property->name] = $property->getValue();
            }
        }

        foreach ($this->singletons as $abstract => $singleton) {
            $values['#'.$abstract] = $singleton;
        }

        return $this->snapshot->fingerprint((object) $values);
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
