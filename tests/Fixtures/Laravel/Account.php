<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    public static function total(): int
    {
        return (int) self::query()->sum('balance');
    }

    public function sendTo(int $to, int $amount): void
    {
        self::query()->whereKey($this->id)->decrement('balance', $amount);
        self::query()->whereKey($to)->increment('balance', $amount);
    }

    public function safeSendTo(int $to, int $amount): void
    {
        DB::transaction(fn () => $this->sendTo($to, $amount));
    }

    protected static function newFactory(): Factory
    {
        return AccountFactory::new();
    }
}
