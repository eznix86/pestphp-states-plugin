<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Database;

use Closure;
use Illuminate\Database\Connection;

interface Backend
{
    public function start(Scheduler $scheduler, int $requests): void;

    public function enter(int $id): void;

    public function owns(Connection $connection): bool;

    public function abort(int $id, ?int $mark): void;

    public function probes(): bool;

    public function level(int $id): int;

    /**
     * @param  Closure(): void  $look
     */
    public function committed(Closure $look): void;

    public function finish(): void;
}
