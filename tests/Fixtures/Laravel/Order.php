<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function pay(int $amount): void
    {
        if ($this->status !== 'pending') {
            throw new NotAllowed;
        }

        $this->attempt($amount);
    }

    public function retry(int $amount): void
    {
        if ($this->status !== 'unknown') {
            throw new NotAllowed;
        }

        $this->attempt($amount);
    }

    public function cancel(): void
    {
        if (! in_array($this->status, ['pending', 'unknown'], true)) {
            throw new NotAllowed;
        }

        $this->update(['status' => 'cancelled']);
    }

    public function checkout(bool $guarded = false): void
    {
        if ($this->status !== 'pending') {
            throw new NotAllowed;
        }

        ChargeOrder::dispatch($this->id, $guarded);
    }

    public function settleAtomically(): void
    {
        DB::transaction(function (): void {
            $this->update(['status' => 'paid']);

            throw new NotAllowed;
        });
    }

    public function settleThenFail(): void
    {
        $this->update(['status' => 'paid']);

        throw new NotAllowed;
    }

    public function remove(): void
    {
        $this->delete();
    }

    public function refund(): void
    {
        $this->payments()->update(['amount' => 0]);
    }

    public function receiptLater(): void
    {
        SendReceipt::dispatch($this)->delay(300);
    }

    public function receiptOn(?string $connection = null): void
    {
        SendReceipt::dispatch($this)->onQueue('emails')->onConnection($connection);
    }

    public function receiptAfterCommit(bool $fail): void
    {
        try {
            DB::transaction(function () use ($fail): void {
                $this->update(['status' => 'committed']);
                SendReceipt::dispatch($this)->afterCommit();
                $this->update(['note' => 'in transaction']);

                if ($fail) {
                    throw new NotAllowed;
                }
            });
        } catch (NotAllowed) {
        }
    }

    public function closureJob(): void
    {
        $id = $this->id;

        dispatch(function () use ($id): void {
            self::query()->whereKey($id)->update(['note' => 'closure ran']);
        });
    }

    public function stringJob(): void
    {
        Queue::push(NoteWriter::class.'@mark', ['id' => $this->id]);
    }

    public function chain(bool $failing): void
    {
        Bus::chain([
            new ChainLink($this->id, 'a'),
            new ChainLink($this->id, 'b', $failing),
            new ChainLink($this->id, 'c'),
        ])->dispatch();
    }

    public function chargeLater(): void
    {
        FlakyCharge::dispatch($this->id);
    }

    public function note(string $text): void
    {
        $this->update(['note' => $text]);
    }

    public function tamper(): void
    {
        self::query()->whereKey($this->id)->toBase()->update(['status' => 'tampered']);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    protected static function newFactory(): Factory
    {
        return OrderFactory::new();
    }

    private function attempt(int $amount): void
    {
        $payment = $this->payments()->create(['amount' => $amount]);

        try {
            $result = app(PaymentGateway::class)->charge($amount, 'attempt-'.$payment->id);
        } catch (TimeoutException) {
            $this->update(['status' => 'unknown']);

            return;
        }

        $this->update(['status' => $result === 'ok' ? 'paid' : 'declined']);
    }
}
