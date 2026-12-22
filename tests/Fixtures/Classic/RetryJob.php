<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class RetryJob
{
    private string $status = 'queued';

    private int $attempts = 0;

    public function __construct(private readonly Api $api, private readonly ?int $maxAttempts = null) {}

    public function run(): void
    {
        if ($this->status !== 'queued') {
            throw new NotAllowed;
        }

        try {
            $this->api->call();
            $this->status = 'done';
        } catch (BusyException) {
            $this->status = $this->maxAttempts !== null && ++$this->attempts >= $this->maxAttempts ? 'gaveUp' : 'backoff';
        }
    }

    public function wake(): void
    {
        if ($this->status !== 'backoff') {
            throw new NotAllowed;
        }

        $this->status = 'queued';
    }

    public function isQueued(): bool
    {
        return $this->status === 'queued';
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['done', 'gaveUp'], true);
    }
}
