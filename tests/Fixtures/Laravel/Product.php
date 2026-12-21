<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

final class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @var list<int>
     */
    public static array $seen = [];

    /**
     * @var list<int>
     */
    public static array $stocks = [];

    public static int $turn = 0;

    public static int $last = 0;

    protected $guarded = [];

    /**
     * @return HasMany<Purchase, $this>
     */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function purchase(): void
    {
        $this->sell(self::query()->find($this->id));
    }

    public function safePurchase(): void
    {
        DB::transaction(fn () => $this->sell(self::query()->lockForUpdate()->find($this->id)));
    }

    public function transactionalPurchase(): void
    {
        DB::transaction(fn () => $this->sell(self::query()->find($this->id)));
    }

    public function upgradingPurchase(): void
    {
        DB::transaction(fn () => $this->sell(self::query()->sharedLock()->find($this->id)));
    }

    public function peek(): void
    {
        DB::transaction(function (): void {
            Purchase::query()->create(['product_id' => $this->id]);
            self::$seen[] = Purchase::query()->count();
        });
    }

    public function fillOrLook(): void
    {
        if (self::$turn++ % 2 === 0) {
            DB::transaction(function (): void {
                self::query()->whereKey($this->id)->update(['stock' => 9]);
                self::$stocks[] = (int) self::query()->find($this->id)?->stock;
            });

            return;
        }

        self::$stocks[] = (int) self::query()->find($this->id)?->stock;
    }

    public function bump(): void
    {
        DB::transaction(fn () => self::query()->whereKey(1 + (self::$turn++ % 2))->increment('stock'));
    }

    public function stamp(): void
    {
        $row = 1 + (self::$turn++ % 2);
        self::query()->whereKey($row)->increment('stock');
        self::$last = $row;
    }

    public function lockEither(): void
    {
        DB::transaction(function (): void {
            $byScan = self::$turn++ % 2 === 0;
            $byScan ? self::query()->where('stock', '>=', 0)->lockForUpdate()->get() : self::query()->whereKey($this->id)->lockForUpdate()->first();
            self::query()->count();
        });
    }

    protected static function newFactory(): Factory
    {
        return ProductFactory::new();
    }

    private function sell(?self $product): void
    {
        if (! $product instanceof self || $product->stock < 1) {
            throw new OutOfStock;
        }

        self::query()->whereKey($this->id)->update(['stock' => $product->stock - 1]);
        Purchase::query()->create(['product_id' => $this->id]);
    }
}
