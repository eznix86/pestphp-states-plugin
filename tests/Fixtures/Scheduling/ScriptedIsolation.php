<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Eznix86\PestStates\Database\Isolation;

final class ScriptedIsolation implements Isolation
{
    public function enter(int $id): void {}

    public function leave(): void {}

    public function shared(): string
    {
        return '';
    }
}
