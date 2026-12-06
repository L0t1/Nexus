<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CsatSurvey extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'merchant_id', 'order_id', 'contact_id', 'conversation_id',
        'rating', 'feedback', 'status', 'token', 'sent_at', 'completed_at',
    ];

    protected $casts = [
        'rating' => 'integer',
        'sent_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn (CsatSurvey $s) => $s->token = $s->token ?: Str::random(64));
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function getPublicUrlAttribute(): string
    {
        return url("/feedback/{$this->token}");
    }
}
