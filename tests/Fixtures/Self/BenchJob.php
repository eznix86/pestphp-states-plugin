<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class BenchJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly int $id, public readonly bool $fails = false, public readonly ?int $after = null) {}

    public function handle(JobLog $log): void
    {
        $log->started($this->id, $this->tries, $this->after);

        if ($this->fails) {
            throw new TimeoutException;
        }

        $log->succeeded($this->id);
    }

    public function failed(): void {}
}
