<?php

namespace App\Models\Scopes;

use App\Support\CurrentMerchant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts every query on a merchant-owned model to the signed-in user's
 * merchant. Route-model binding therefore returns 404 for another tenant's
 * record before any controller code runs.
 *
 * Outside an authenticated request (webhooks, queued jobs, console
 * commands) there is no current merchant and the scope does nothing: that
 * code must scope its queries explicitly, which it does through the channel
 * or record it is processing.
 */
class MerchantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $merchantId = CurrentMerchant::id();

        if ($merchantId !== null) {
            $builder->where($model->qualifyColumn('merchant_id'), $merchantId);
        }
    }
}
