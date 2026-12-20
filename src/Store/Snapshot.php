<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Closure;
use DateTimeInterface;
use Eznix86\PestStates\Database\Identities;
use Illuminate\Database\Eloquent\Model;
use Mockery\LegacyMockInterface;
use Mockery\MockInterface;
use ReflectionClass;
use ReflectionObject;
use UnitEnum;

final readonly class Snapshot
{
    private const int DEPTH = 6;

    /**
     * @param  list<string>  $ignoring
     */
    public function __construct(private array $ignoring = [], private ?Identities $identities = null) {}

    /**
     * @return array<string, mixed>
     */
    public function fields(object $object): array
    {
        $fields = [];

        foreach ($this->properties($object) as $name => $value) {
            if (in_array($name, $this->ignoring, true)) {
                continue;
            }

            $fields[$name] = $this->normalize($this->identities instanceof Identities ? $this->identities->named($name, $value) : $value, 1);
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public function display(object $object): array
    {
        return array_map($this->short(...), $this->fields($object));
    }

    public function fingerprint(object $object): string
    {
        return md5(serialize($this->fields($object)));
    }

    public function short(mixed $value): string
    {
        return match (true) {
            $value instanceof Tag => $value->label,
            is_string($value) => "'".(strlen($value) > 24 ? substr($value, 0, 21).'...' : $value)."'",
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_scalar($value) => (string) $value,
            is_array($value) && is_string($value['#class'] ?? null) => $value['#class'],
            is_array($value) => $this->shortArray($value),
            default => get_debug_type($value),
        };
    }

    /**
     * @param  array<int|string, mixed>  $value
     */
    private function shortArray(array $value): string
    {
        $isList = array_is_list($value);
        $items = [];

        foreach (array_slice($value, 0, 4, true) as $key => $item) {
            $items[] = ($isList ? '' : $this->short($key).' => ').$this->short($item);
        }

        return '['.implode(', ', $items).(count($value) > 4 ? ', ...' : '').']';
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return ReflectionClass<object>|null
     */
    private static function parent(ReflectionClass $class): ?ReflectionClass
    {
        $parent = $class->getParentClass();

        return $parent === false ? null : $parent;
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(object $object): array
    {
        $properties = [];

        for ($class = new ReflectionObject($object); $class instanceof ReflectionClass; $class = self::parent($class)) {
            foreach ($class->getProperties() as $property) {
                $name = $property->getName();

                if ($property->isStatic() || isset($properties[$name]) || str_contains($name, 'mockery') || ! $property->isInitialized($object)) {
                    continue;
                }

                $properties[$name] = $property->getValue($object);
            }
        }

        return $properties;
    }

    private function normalize(mixed $value, int $depth): mixed
    {
        if (is_array($value)) {
            return $depth > self::DEPTH ? new Tag('[...]') : array_map(fn (mixed $item): mixed => $this->normalize($item, $depth + 1), $value);
        }

        if (! is_object($value)) {
            return $value;
        }

        return match (true) {
            $value instanceof MockInterface => new Tag('fake '.$this->mocked($value)),
            $value instanceof Closure => new Tag('closure'),
            $value instanceof UnitEnum => new Tag($value::class.'::'.$value->name),
            $value instanceof DateTimeInterface => new Tag($value->format(DATE_ATOM)),
            $depth > self::DEPTH => new Tag($value::class),
            $value instanceof Model && $this->identities instanceof Identities => ['#class' => $value::class, 'key' => $this->identities->identify($value->getTable(), $value->getKey())],
            default => ['#class' => $value::class, ...$this->objectFields($value, $depth)],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function objectFields(object $object, int $depth): array
    {
        $fields = [];

        foreach ($this->properties($object) as $name => $value) {
            if (! in_array($name, $this->ignoring, true)) {
                $fields[$name] = $this->normalize($this->identities instanceof Identities ? $this->identities->named($name, $value) : $value, $depth + 1);
            }
        }

        return $fields;
    }

    private function mocked(MockInterface $mock): string
    {
        $interfaces = array_values(array_diff(class_implements($mock), [MockInterface::class, LegacyMockInterface::class]));

        $parent = get_parent_class($mock);

        return $parent === false ? ($interfaces[0] ?? $mock::class) : $parent;
    }
}
