<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Eznix86\PestStates\Database\Isolation;

final class ScriptedIsolation implements Isolation
{
    public ?int $current = null;

    public string $shared = '';

    /**
     * @var list<string>
     */
    public array $log = [];

    public function enter(int $id): void
    {
        $this->current = $id;
        $this->log[] = 'enter '.$id;
    }

    public function leave(): void
    {
        $this->current = null;
        $this->log[] = 'leave';
    }

    public function shared(): string
    {
        return $this->shared;
    }
}
