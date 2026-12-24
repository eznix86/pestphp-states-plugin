<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

final class ScriptedJob
{
    use InteractsWithQueue;
    use Queueable;

    public ?int $tries = 3;

    /**
     * @var list<int>
     */
    public array $attemptsSeen = [];

    /**
     * @var list<Throwable>
     */
    public array $failures = [];

    public function __construct(public string $action, public mixed $argument = 0, public ?Throwable $thenThrow = null) {}

    public function handle(): void
    {
        $this->attemptsSeen[] = $this->attempts();

        match ($this->action) {
            'release' => $this->release($this->argument),
            'fail' => $this->fail($this->argument),
            'delete' => $this->delete(),
            default => null,
        };

        if ($this->thenThrow instanceof Throwable) {
            throw $this->thenThrow;
        }
    }

    public function failed(Throwable $e): void
    {
        $this->failures[] = $e;
    }
}
