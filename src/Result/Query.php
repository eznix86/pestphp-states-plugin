<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

final readonly class Query
{
    public function __construct(
        public int $fiber,
        public QueryType $type,
        public string $sql = '',
        public ?string $table = null,
        public bool $locked = false,
    ) {}
}
