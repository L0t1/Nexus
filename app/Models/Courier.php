<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A delivery company or driver the merchant works with. Nexus does not call
 * any courier API: the merchant enters tracking numbers and statuses, and
 * reconciles the cash the courier collected (COD) against settlements.
 */
class Courier extends Model
{
    use BelongsToMerchant, SoftDeletes;

    protected $fillable = ['merchant_id', 'name', 'phone', 'tracking_url', 'fee_per_parcel', 'notes', 'is_active'];

    protected $casts = [
        'fee_per_parcel' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<CourierSettlement, $this> */
    public function settlements(): HasMany
    {
        return $this->hasMany(CourierSettlement::class);
    }

    /** Public tracking link, when the merchant gave a URL with a {tracking} placeholder. */
    public function trackingLink(?string $trackingNumber): ?string
    {
        if (! $trackingNumber || ! $this->tracking_url || ! str_contains($this->tracking_url, '{tracking}')) {
            return null;
        }

        return str_replace('{tracking}', rawurlencode($trackingNumber), $this->tracking_url);
    }
}
