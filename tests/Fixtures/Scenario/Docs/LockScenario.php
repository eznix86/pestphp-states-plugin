<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class LockScenario implements Scenario
{
    public function start(): void
    {
        Client::query()->create(['id' => 1, 'state' => 'idle']);
        Client::query()->create(['id' => 2, 'state' => 'idle']);
        Lock::query()->create(['id' => 1]);
    }

    public function request(int $id): void
    {
        $client = Client::query()->findOrFail($id);

        if ($client->state !== 'idle') {
            throw new NotAllowed;
        }

        $client->update(['state' => 'waiting']);
    }

    public function grant(int $id): void
    {
        $client = Client::query()->findOrFail($id);
        $lock = Lock::query()->findOrFail(1);

        if ($client->state !== 'waiting' || $lock->holder !== null) {
            throw new NotAllowed;
        }

        $lock->update(['holder' => $id]);
        $client->update(['state' => 'holding', 'served_at' => '2026-01-01 09:00:00']);
    }

    public function release(int $id): void
    {
        $client = Client::query()->findOrFail($id);

        if ($client->state !== 'holding') {
            throw new NotAllowed;
        }

        Lock::query()->findOrFail(1)->update(['holder' => null]);
        $client->update(['state' => 'idle']);
    }
}
