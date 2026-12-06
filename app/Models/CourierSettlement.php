<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A payout of collected cash-on-delivery money from a courier to the merchant. */
class CourierSettlement extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'merchant_id', 'courier_id', 'created_by', 'reference', 'settled_on', 'order_count',
        'expected_amount', 'fees_amount', 'received_amount', 'difference', 'notes',
    ];

    protected $casts = [
        'settled_on' => 'date',
        'order_count' => 'integer',
        'expected_amount' => 'decimal:2',
        'fees_amount' => 'decimal:2',
        'received_amount' => 'decimal:2',
        'difference' => 'decimal:2',
    ];

    /** @return BelongsTo<Courier, $this> */
    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
