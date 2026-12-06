<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'merchant_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    // ─── Relationships ────────────────────────────

    /** @return HasOne<Merchant, $this> */
    public function ownedMerchant(): HasOne
    {
        return $this->hasOne(Merchant::class, 'user_id');
    }

    /** @return BelongsTo<Merchant, $this> */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }

    /** @return HasMany<Conversation, $this> */
    public function assignedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'assigned_to');
    }

    /** @return HasMany<Message, $this> */
    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    // ─── Helpers ──────────────────────────────────

    protected ?Merchant $resolvedMerchant = null;

    public function getMerchantAttribute(): ?Merchant
    {
        if ($this->resolvedMerchant !== null) {
            return $this->resolvedMerchant;
        }

        $this->resolvedMerchant = $this->ownedMerchant ?? $this->employer;

        return $this->resolvedMerchant;
    }
}
