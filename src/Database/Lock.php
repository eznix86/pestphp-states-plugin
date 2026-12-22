<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final readonly class Lock
{
    public function __construct(
        public string $table,
        public string $rows,
        public bool $exclusive,
    ) {}

    public function equals(self $other): bool
    {
        return $this->table === $other->table && $this->rows === $other->rows && $this->exclusive === $other->exclusive;
    }

    public function conflictsWith(self $other): bool
    {
        return $this->table === $other->table
            && ($this->exclusive || $other->exclusive)
            && ($this->rows === '*' || $other->rows === '*' || $this->rows === $other->rows);
    }
}
