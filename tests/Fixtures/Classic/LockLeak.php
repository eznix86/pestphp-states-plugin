<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;

final class LockLeak
{
    private bool $locked = false;

    private string $status = 'idle';

    public function __construct(private readonly Backend $backend, private readonly bool $releasesOnError = false) {}

    public function run(): void
    {
        if ($this->locked || $this->status === 'done') {
            throw new NotAllowed;
        }

        $this->locked = true;

        try {
            $this->backend->fetch();
            $this->status = 'done';
        } catch (TimeoutException) {
            $this->status = 'failed';

            if (! $this->releasesOnError) {
                return;
            }
        }

        $this->locked = false;
    }

    public function isDone(): bool
    {
        return $this->status === 'done';
    }
}
