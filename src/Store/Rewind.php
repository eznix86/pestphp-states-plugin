<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Illuminate\Support\Enumerable;
use ReflectionObject;
use ReflectionProperty;

final class Rewind
{
    /**
     * @var list<array{object: object, deep: bool, values: array<int, array{property: ReflectionProperty, value: mixed}>}>
     */
    private array $saved = [];

    /**
     * @param  list<object>  $objects
     */
    public function __construct(array $objects)
    {
        foreach ($objects as $object) {
            $deep = Statics::owned($object);
            $this->saved[] = ['object' => $object, 'deep' => $deep, 'values' => $this->read($object, $deep)];
        }
    }

    public function restore(): void
    {
        foreach ($this->saved as $saved) {
            foreach ($saved['values'] as $value) {
                $value['property']->setValue($saved['object'], self::copy($value['value'], $saved['deep']));
            }
        }
    }

    /**
     * @return array<int, array{property: ReflectionProperty, value: mixed}>
     */
    private function read(object $object, bool $deep): array
    {
        $values = [];

        foreach ((new ReflectionObject($object))->getProperties() as $property) {
            if (! $property->isStatic() && ! $property->isReadOnly() && $property->isInitialized($object)) {
                $values[] = ['property' => $property, 'value' => self::copy($property->getValue($object), $deep)];
            }
        }

        return $values;
    }

    private static function copy(mixed $value, bool $deep): mixed
    {
        $data = is_array($value) || $value instanceof Enumerable || (is_object($value) && Statics::owned($value));

        return $deep && $data ? Clones::value($value) : $value;
    }
}
