<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Queue;

use Carbon\Carbon;
use Eznix86\PestStates\Support\Name;
use Illuminate\Queue\CallQueuedClosure;
use ReflectionFunction;
use Throwable;

final class PendingJob
{
    public int $attempts = 0;

    public function __construct(
        public readonly object|string $job,
        public readonly mixed $data,
        public readonly ?string $queue,
        public readonly ?string $connection,
        public readonly ?Carbon $due,
        public readonly ?int $delay,
    ) {}

    public function key(): string
    {
        return is_object($this->job) ? $this->job::class : $this->job;
    }

    public function label(): string
    {
        return 'job '.$this->name()
            .($this->queue === null ? '' : ' on '.$this->queue)
            .($this->connection === null ? '' : ' via '.$this->connection)
            .($this->delay === null ? '' : ' (after '.self::duration($this->delay).')')
            .($this->attempts === 0 ? '' : ' (attempt '.($this->attempts + 1).')');
    }

    public static function duration(int $seconds): string
    {
        return match (true) {
            $seconds > 0 && $seconds % 86400 === 0 => intdiv($seconds, 86400).'d',
            $seconds > 0 && $seconds % 3600 === 0 => intdiv($seconds, 3600).'h',
            $seconds > 0 && $seconds % 60 === 0 => intdiv($seconds, 60).'m',
            default => $seconds.'s',
        };
    }

    private function name(): string
    {
        if (! $this->job instanceof CallQueuedClosure) {
            return Name::short($this->key());
        }

        try {
            $reflection = new ReflectionFunction($this->job->closure->getClosure());

            return 'closure at '.basename((string) $reflection->getFileName()).':'.$reflection->getStartLine();
        } catch (Throwable) {
            return 'closure';
        }
    }
}
