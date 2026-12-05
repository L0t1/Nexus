<?php

namespace App\Support;

use App\Models\Merchant;
use Illuminate\Support\Facades\Auth;

/**
 * The tenant of the current authenticated request, if any.
 */
class CurrentMerchant
{
    public static function get(): ?Merchant
    {
        if (! Auth::hasUser()) {
            return null;
        }

        return Auth::user()?->merchant;
    }

    public static function id(): ?int
    {
        return self::get()?->id;
    }
}
