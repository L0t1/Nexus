<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use BelongsToMerchant, SoftDeletes;

    protected $fillable = ['merchant_id', 'product_id', 'name', 'sku', 'price', 'stock', 'is_active', 'position'];

    protected $casts = [
        'price' => 'decimal:2',
        'stock' => 'integer',
        'reserved' => 'integer',
        'is_active' => 'boolean',
        'position' => 'integer',
    ];

    protected $appends = ['available'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** Stock that can still be promised to new orders. */
    public function getAvailableAttribute(): int
    {
        return max(0, (int) $this->stock - (int) $this->reserved);
    }

    public function effectivePrice(): string
    {
        return (string) ($this->price ?? $this->product->price);
    }
}
