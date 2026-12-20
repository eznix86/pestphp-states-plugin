<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

final readonly class Access
{
    public function __construct(
        public string $table,
        public string $rows,
        public bool $writes,
    ) {}

    public function overlaps(self $other): bool
    {
        return $this->table === $other->table
            && ($this->rows === '*' || $other->rows === '*' || $this->rows === $other->rows);
    }

    public function conflictsWith(self $other): bool
    {
        return ($this->writes || $other->writes) && $this->overlaps($other);
    }
}
