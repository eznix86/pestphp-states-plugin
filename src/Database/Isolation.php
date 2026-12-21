<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

interface Isolation
{
    public function enter(int $id): void;

    public function leave(): void;

    public function shared(): string;
}
