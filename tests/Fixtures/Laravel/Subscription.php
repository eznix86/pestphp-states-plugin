<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

final class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['access' => 'boolean', 'trial_ends_at' => 'datetime'];

    /**
     * @return HasMany<RenewalCharge, $this>
     */
    public function renewalCharges(): HasMany
    {
        return $this->hasMany(RenewalCharge::class);
    }

    public function convert(bool $checksTrialEnd = false): void
    {
        if ($this->status !== 'trial' || ($checksTrialEnd && now()->lt($this->trial_ends_at))) {
            throw new NotAllowed;
        }

        $this->update(['status' => 'active']);
    }

    public function failPayment(): void
    {
        if ($this->status !== 'active') {
            throw new NotAllowed;
        }

        $this->update(['status' => 'past_due']);
    }

    public function recover(): void
    {
        if ($this->status !== 'past_due') {
            throw new NotAllowed;
        }

        $this->update(['status' => 'active']);
    }

    public function cancel(bool $revokesAccess = false): void
    {
        if ($this->status === 'cancelled') {
            throw new NotAllowed;
        }

        $keepsAccess = ! $revokesAccess && $this->status === 'past_due';

        $this->update(['status' => 'cancelled', 'access' => $keepsAccess]);
    }

    public function renewLater(bool $guarded = false): void
    {
        if ($this->status !== 'active') {
            throw new NotAllowed;
        }

        ChargeRenewal::dispatch($this->id, $guarded);
    }

    public function renew(int $period, bool $locked = false): void
    {
        DB::transaction(function () use ($period, $locked): void {
            $query = self::query();
            $row = ($locked ? $query->lockForUpdate() : $query)->find($this->id);

            if (! $row instanceof self || $row->status !== 'active' || $row->period >= $period) {
                throw new NotAllowed;
            }

            $row->renewalCharges()->create(['period' => $period, 'charged_while' => $row->status]);
            self::query()->whereKey($this->id)->update(['period' => $period]);
        });
    }

    protected static function newFactory(): Factory
    {
        return SubscriptionFactory::new();
    }
}
