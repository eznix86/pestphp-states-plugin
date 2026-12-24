<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\PaymentGateway;
use Eznix86\PestStates\Tests\Fixtures\TimeoutException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PDOException;

final class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    public static int $turn = 0;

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

    public function shipOrPay(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(fn () => $this->stamp($ships ? ['status' => 'shipped'] : ['note' => 'paid']));
    }

    public function shipOnlyWhenPaid(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            if (! $ships) {
                $this->stamp(['note' => 'paid']);

                return;
            }

            if (self::query()->lockForUpdate()->find($this->id)?->note !== 'paid') {
                throw new NotAllowed;
            }

            $this->stamp(['status' => 'shipped']);
        });
    }

    public function shipThenMarkPaid(): void
    {
        $this->stamp(['status' => 'shipped']);
        $this->stamp(['note' => 'paid']);
    }

    public function shipAndMarkPaidTogether(): void
    {
        DB::transaction(function (): void {
            $this->stamp(['status' => 'shipped']);
            $this->stamp(['note' => 'paid']);
        });
    }

    public function shipThenRollBack(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            if (! $ships) {
                $this->stamp(['note' => 'paid']);

                return;
            }

            $this->stamp(['status' => 'shipped']);

            throw new NotAllowed;
        });
    }

    public function shipThenUnship(): void
    {
        DB::transaction(function (): void {
            $this->stamp(['status' => 'shipped']);
            $this->stamp(['status' => 'pending']);
        });
    }

    public function payThenRefund(): void
    {
        DB::transaction(fn () => $this->stamp(['note' => 'paid']));
        DB::transaction(fn () => $this->stamp(['note' => '']));
    }

    public function shipWithQueryingCallback(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            $this->stamp($ships ? ['status' => 'shipped'] : ['note' => 'paid']);
            $ships && DB::afterCommit(fn () => self::query()->count());
        });
    }

    public function shipWithThrowingCallback(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            $this->stamp($ships ? ['status' => 'shipped'] : ['note' => 'paid']);
            $ships && DB::afterCommit(fn () => throw new NotAllowed);
        });
    }

    public function shipAfterSwallowedDeadlock(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            if (! $ships) {
                $this->stamp(['note' => 'paid']);

                return;
            }

            try {
                DB::transaction(fn () => throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'));
            } catch (DeadlockException) {
            }

            $this->stamp(['status' => 'shipped']);
        });
    }

    public function shipWithCommentedUpdate(): void
    {
        $ships = self::$turn++ % 2 === 0;

        $ships
            ? DB::statement("/* ship */ update orders set status = 'shipped' where id = ?", [$this->id])
            : $this->stamp(['note' => 'paid']);
    }

    public function shipThroughImplicitCommit(): void
    {
        $ships = self::$turn++ % 2 === 0;

        DB::transaction(function () use ($ships): void {
            if (! $ships) {
                $this->stamp(['note' => 'paid']);

                return;
            }

            $this->stamp(['status' => 'shipped']);
            DB::statement('truncate table payments');
            $this->stamp(['note' => 'paid']);
        });
    }

    public function chargeNow(bool $locked = false): void
    {
        $this->inTurn($locked, function (): void {
            if (self::query()->whereKey($this->id)->value('status') !== 'pending') {
                throw new NotAllowed;
            }

            $this->stamp(['note' => 'paid']);
        });
    }

    public function cancelNow(bool $locked = false): void
    {
        $this->inTurn($locked, function (): void {
            if (self::query()->whereKey($this->id)->value('note') === 'paid') {
                throw new NotAllowed;
            }

            $this->stamp(['status' => 'cancelled']);
        });
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function chargeReleasing(bool $recheck = false): void
    {
        ReleasingCharge::dispatch($this->id, $recheck);
    }

    public function interact(string $action): void
    {
        Interacting::dispatch($this->id, $action);
    }

    protected static function newFactory(): Factory
    {
        return OrderFactory::new();
    }

    private function inTurn(bool $locked, \Closure $work): void
    {
        if (! $locked) {
            $work();

            return;
        }

        DB::transaction(function () use ($work): void {
            self::query()->whereKey($this->id)->lockForUpdate()->first();
            $work();
        });
    }

    /**
     * @param  array<string, string>  $values
     */
    private function stamp(array $values): void
    {
        self::query()->whereKey($this->id)->update($values);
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
