<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Mockery\LegacyMockInterface;
use ReflectionClass;
use ReflectionProperty;

final class Statics
{
    /**
     * @var list<ReflectionProperty>
     */
    private static array $properties = [];

    private static int $known = 0;

    /**
     * @var list<array{property: ReflectionProperty, value: mixed}>
     */
    private array $saved = [];

    public static function save(): self
    {
        $statics = new self;

        foreach (self::found() as $property) {
            if ($property->isInitialized()) {
                $statics->saved[] = ['property' => $property, 'value' => Clones::value($property->getValue())];
            }
        }

        return $statics;
    }

    public function restore(): void
    {
        foreach ($this->saved as $saved) {
            $saved['property']->setValue(null, Clones::value($saved['value']));
        }
    }

    /**
     * @return array<class-string, array<string, mixed>>
     */
    public static function values(): array
    {
        $values = [];

        foreach (self::found() as $property) {
            if ($property->isInitialized() && ! self::untouched($property)) {
                $values[$property->class][$property->name] = $property->getValue();
            }
        }

        return $values;
    }

    /**
     * @param  class-string|object  $subject
     */
    public static function owned(string|object $subject): bool
    {
        $class = new ReflectionClass($subject);
        $file = $class->getFileName();

        return $file !== false
            && ! str_contains($file, "eval()'d")
            && ! str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)
            && ! str_starts_with($file, dirname(__DIR__).DIRECTORY_SEPARATOR)
            && ! $class->implementsInterface(LegacyMockInterface::class);
    }

    /**
     * @return list<ReflectionProperty>
     */
    private static function found(): array
    {
        $classes = get_declared_classes();

        foreach (array_slice($classes, self::$known) as $name) {
            if (! self::owned($name)) {
                continue;
            }

            $class = new ReflectionClass($name);

            foreach ($class->getProperties(ReflectionProperty::IS_STATIC) as $property) {
                if ($property->class === $class->name) {
                    self::$properties[] = $property;
                }
            }
        }

        self::$known = count($classes);

        return self::$properties;
    }

    private static function untouched(ReflectionProperty $property): bool
    {
        return $property->hasDefaultValue() && $property->getValue() === $property->getDefaultValue();
    }
}
