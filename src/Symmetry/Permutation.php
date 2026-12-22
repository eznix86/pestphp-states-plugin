<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Symmetry;

final readonly class Permutation
{
    /**
     * @var array<int, int|string>
     */
    private array $ints;

    /**
     * @var array<string, int|string>
     */
    private array $strings;

    /**
     * @var array<int|string, int|string>
     */
    private array $keys;

    /**
     * @param  list<array{int|string, int|string}>  $pairs
     */
    public function __construct(private array $pairs)
    {
        $ints = [];
        $strings = [];
        $keys = [];

        foreach ($pairs as [$from, $to]) {
            $keys[$from] = $to;

            if (is_int($from)) {
                $ints[$from] = $to;
            } else {
                $strings[$from] = $to;
            }
        }

        $this->ints = $ints;
        $this->strings = $strings;
        $this->keys = $keys;
    }

    public function image(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => $this->array($value),
            is_int($value) => $this->ints[$value] ?? $value,
            is_string($value) => $this->strings[$value] ?? $value,
            default => $value,
        };
    }

    /**
     * @return list<int|string>
     */
    public function moved(): array
    {
        return array_values(array_map(
            fn (array $pair): int|string => $pair[0],
            array_filter($this->pairs, fn (array $pair): bool => $pair[0] !== $pair[1]),
        ));
    }

    public function weight(): int
    {
        return count($this->moved());
    }

    public function then(self $next): self
    {
        return new self(array_map(fn (array $pair): array => [$pair[0], $next->value($pair[1])], $this->pairs));
    }

    public function value(int|string $value): int|string
    {
        return is_int($value) ? ($this->ints[$value] ?? $value) : ($this->strings[$value] ?? $value);
    }

    public function signature(): string
    {
        return serialize($this->pairs);
    }

    public function key(int|string $key): int|string
    {
        return $this->keys[$key] ?? $key;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function array(array $value): array
    {
        $object = array_key_exists('#class', $value);
        $image = [];

        foreach ($value as $key => $item) {
            $image[$object ? $key : $this->key($key)] = $this->image($item);
        }

        return $image;
    }
}
