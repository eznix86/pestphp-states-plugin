<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Contracts\Cache\Store;

final class ExternalStore implements Store
{
    /**
     * @var array<string, mixed>
     */
    private array $items = [];

    public function get($key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function many(array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key): mixed => $this->get($key), $keys));
    }

    public function put($key, $value, $seconds): bool
    {
        $this->items[$key] = $value;

        return true;
    }

    public function putMany(array $values, $seconds): bool
    {
        $this->items = $values + $this->items;

        return true;
    }

    public function increment($key, $value = 1): int
    {
        return $this->items[$key] = (int) ($this->items[$key] ?? 0) + $value;
    }

    public function decrement($key, $value = 1): int
    {
        return $this->increment($key, -$value);
    }

    public function forever($key, $value): bool
    {
        return $this->put($key, $value, 0);
    }

    public function forget($key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function touch($key, $seconds): bool
    {
        return isset($this->items[$key]);
    }

    public function flush(): bool
    {
        $this->items = [];

        return true;
    }

    public function getPrefix(): string
    {
        return '';
    }
}
