<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Result\FakeCall;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class Calls
{
    /**
     * @param  list<class-string>  $faked
     * @param  Closure(): list<FakeCall>  $history
     */
    public function __construct(private array $faked, private Closure $history) {}

    public function freeze(): self
    {
        $calls = ($this->history)();

        return new self($this->faked, fn (): array => $calls);
    }

    /**
     * @param  class-string  $class
     * @param  array<int|string, mixed>  $filter
     */
    public function count(string $class, string $method, array $filter): int
    {
        if (! in_array($class, $this->faked, true)) {
            throw new LogicException(sprintf('[%s] is not faked, so the state has no calls for it. Add fake(%s::class, ...).', $class, $class));
        }

        $unknown = array_diff(array_keys($filter), ['returned']);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('calls() has no filter [%s]. Use returned:.', implode(', ', $unknown)));
        }

        return count(array_filter(
            ($this->history)(),
            fn (FakeCall $call): bool => $call->class === $class && $call->method === $method && (! array_key_exists('returned', $filter) || self::matches($call->outcome, $filter['returned'])),
        ));
    }

    private static function matches(mixed $outcome, mixed $returned): bool
    {
        if ($outcome instanceof Throwable) {
            return is_string($returned) ? $outcome instanceof $returned : $returned instanceof Throwable && $outcome::class === $returned::class;
        }

        return $outcome === $returned;
    }
}
