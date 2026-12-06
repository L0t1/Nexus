<?php

namespace App\Models\Concerns;

use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Support\CurrentMerchant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant ownership for models with a merchant_id column.
 */
trait BelongsToMerchant
{
    public static function bootBelongsToMerchant(): void
    {
        static::addGlobalScope(new MerchantScope);

        static::creating(function ($model) {
            if (empty($model->merchant_id) && ($id = CurrentMerchant::id()) !== null) {
                $model->merchant_id = $id;
            }
        });
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function belongsToMerchant(?Merchant $merchant): bool
    {
        return $merchant !== null && (int) $this->merchant_id === (int) $merchant->id;
    }
}
