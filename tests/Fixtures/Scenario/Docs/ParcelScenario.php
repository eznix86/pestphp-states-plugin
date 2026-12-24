<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Docs;

use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class ParcelScenario implements Scenario
{
    public function start(): void
    {
        Parcel::query()->create(['id' => 1, 'status' => 'pending']);
    }

    public function pay(): void
    {
        $parcel = Parcel::query()->findOrFail(1);

        if ($parcel->status !== 'pending') {
            throw new NotAllowed;
        }

        $parcel->update(['status' => 'paid', 'paid_at' => '2026-01-01 09:00:00']);
    }

    public function ship(): void
    {
        $parcel = Parcel::query()->findOrFail(1);

        if ($parcel->status !== 'paid') {
            throw new NotAllowed;
        }

        $parcel->update(['status' => 'shipped', 'shipped_at' => '2026-01-01 10:00:00']);
    }

    public function cancel(): void
    {
        $parcel = Parcel::query()->findOrFail(1);

        if (! in_array($parcel->status, ['pending', 'paid'], true)) {
            throw new NotAllowed;
        }

        $parcel->update(['status' => 'cancelled']);
    }
}
