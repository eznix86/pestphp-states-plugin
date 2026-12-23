<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Support\Facades\DB;

final class Reservation
{
    public function __construct()
    {
        Room::query()->find(1) ?? Room::query()->create(['id' => 1, 'free' => 1]);
        Ticket::query()->find(1) ?? Ticket::query()->create(['id' => 1, 'room_id' => 1, 'status' => 'pending']);
    }

    public function charge(): void
    {
        $ticket = Ticket::query()->findOrFail(1);
        $ticket->update(['note' => 'charging']);
        $ticket->update(['status' => 'paid']);
    }

    public function cancel(): void
    {
        DB::transaction(function (): void {
            Room::query()->whereKey(1)->increment('free');

            foreach (Ticket::query()->whereIn('status', ['pending', 'paid'])->get() as $ticket) {
                $ticket->update(['status' => 'cancelled']);
            }
        });
    }

    public function tickets(): int
    {
        return Ticket::query()->count();
    }
}
