<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Stock fields:
 *   stock     units on hand
 *   reserved  units promised to confirmed orders that have not shipped
 *   available stock - reserved, what new orders may take
 * For a product with variants, stock and reserved are the sums over its
 * variants, kept in step by App\Services\InventoryService.
 */
class Product extends Model
{
    use BelongsToMerchant, HasFactory, SoftDeletes;

    protected $fillable = [
        'merchant_id',
        'name',
        'sku',
        'description',
        'category',
        'image_path',
        'price',
        'cost_price',
        'stock',
        'track_stock',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'stock' => 'integer',
        'reserved' => 'integer',
        'track_stock' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected $appends = ['image_url', 'available'];

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? asset('storage/'.$this->image_path) : null;
    }

    public function getAvailableAttribute(): int
    {
        return max(0, (int) $this->stock - (int) $this->reserved);
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function activeVariants(): HasMany
    {
        return $this->variants()->where('is_active', true);
    }

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->latest('id');
    }

    /** Products that can be ordered right now (active, and in stock when stock is tracked). */
    public function scopeSellable($query)
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->where('track_stock', false)->orWhereColumn('stock', '>', 'reserved'));
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($product) {
            if (empty($product->sku)) {
                $merchantId = $product->merchant_id ?? auth()->user()?->merchant_id;

                do {
                    $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $product->name), 0, 3));
                    if (empty($prefix)) {
                        $prefix = 'PRD';
                    }
                    $sku = $prefix.'-'.strtoupper(substr(uniqid(), -6));
                } while (static::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('merchant_id', $merchantId)->where('sku', $sku)->exists());

                $product->sku = $sku;
            }
        });
    }
}
