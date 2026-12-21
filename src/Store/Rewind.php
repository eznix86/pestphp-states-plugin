<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use ReflectionObject;
use ReflectionProperty;

final class Rewind
{
    /**
     * @var list<array{object: object, values: array<int, array{property: ReflectionProperty, value: mixed}>}>
     */
    private array $saved = [];

    /**
     * @param  list<object>  $objects
     */
    public function __construct(array $objects)
    {
        foreach ($objects as $object) {
            $this->saved[] = ['object' => $object, 'values' => $this->read($object)];
        }
    }

    public function restore(): void
    {
        foreach ($this->saved as $saved) {
            foreach ($saved['values'] as $value) {
                $value['property']->setValue($saved['object'], $value['value']);
            }
        }
    }

    /**
     * @return array<int, array{property: ReflectionProperty, value: mixed}>
     */
    private function read(object $object): array
    {
        $values = [];

        foreach ((new ReflectionObject($object))->getProperties() as $property) {
            if (! $property->isStatic() && ! $property->isReadOnly() && $property->isInitialized($object)) {
                $values[] = ['property' => $property, 'value' => $property->getValue($object)];
            }
        }

        return $values;
    }
}
