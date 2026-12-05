<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only ledger of every change to stock on hand or reserved stock. */
class StockMovement extends Model
{
    use BelongsToMerchant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'merchant_id', 'product_id', 'product_variant_id', 'order_id', 'user_id', 'type',
        'stock_change', 'reserved_change', 'stock_after', 'reserved_after', 'note',
    ];

    protected $casts = [
        'stock_change' => 'integer',
        'reserved_change' => 'integer',
        'stock_after' => 'integer',
        'reserved_after' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id')->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
