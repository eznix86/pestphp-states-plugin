<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final readonly class Footprint
{
    /**
     * @param  list<Access>  $open  rows the request wrote in its open transaction
     */
    public function __construct(
        public ?Access $access,
        public array $open = [],
        public ?Lock $lock = null,
    ) {}

    public static function unknown(): self
    {
        return new self(null);
    }

    public function commutesWith(self $other): bool
    {
        if (! $this->access instanceof Access || ! $other->access instanceof Access) {
            return false;
        }

        return ! $this->access->conflictsWith($other->access)
            && ! array_any($this->open, fn (Access $write): bool => $write->overlaps($other->access))
            && ! array_any($other->open, fn (Access $write): bool => $write->overlaps($this->access))
            && ! ($this->lock instanceof Lock && $other->lock instanceof Lock && $this->lock->conflictsWith($other->lock));
    }
}
