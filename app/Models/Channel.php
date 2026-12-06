<?php

namespace App\Models;

use App\Enums\ChannelStatus;
use App\Enums\Platform;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A connected messaging account: a Facebook Page, an Instagram account, a
 * WhatsApp phone number, a Telegram bot or the merchant's website chat.
 *
 * Credentials are encrypted at rest and hidden from serialisation; use
 * toPublicArray() for anything that reaches the browser.
 */
class Channel extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'merchant_id',
        'platform',
        'external_id',
        'label',
        'credentials',
        'settings',
        'is_active',
        'status',
        'last_error',
        'connected_at',
    ];

    protected $hidden = [
        'credentials',
        'webhook_key',
    ];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'settings' => 'array',
        'is_active' => 'boolean',
        'connected_at' => 'datetime',
    ];

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function platformEnum(): ?Platform
    {
        return Platform::tryFrom($this->platform);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function ensureWebhookKey(): string
    {
        if (! $this->webhook_key) {
            $this->webhook_key = Str::random(48);
            $this->save();
        }

        return $this->webhook_key;
    }

    public function markHealthy(): void
    {
        if ($this->status !== ChannelStatus::Connected->value || $this->last_error !== null) {
            $this->forceFill(['status' => ChannelStatus::Connected->value, 'last_error' => null])->save();
        }
    }

    public function markActionRequired(string $reason): void
    {
        $this->forceFill(['status' => ChannelStatus::ActionRequired->value, 'last_error' => mb_substr($reason, 0, 1000)])->save();
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Safe for the browser: no credentials, no webhook secrets. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform,
            'platform_label' => $this->platformEnum()?->label() ?? $this->platform,
            'external_id' => $this->platform === 'webchat' ? null : $this->external_id,
            'label' => $this->label,
            'is_active' => $this->is_active,
            'status' => $this->status,
            'last_error' => $this->last_error,
            'connected_at' => $this->connected_at?->toISOString(),
            'settings' => collect($this->settings ?? [])->only(['catalog_id', 'username', 'display_phone_number', 'verified_name', 'page_id', 'waba_id', 'greeting', 'accent_color', 'allowed_origins', 'position', 'title', 'collect_phone'])->all(),
        ];
    }
}
