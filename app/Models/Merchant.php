<?php

namespace App\Models;

use App\Notifications\AiQuotaWarning;
use App\Support\Entitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * @property string $subscription_tier a key of config('plans.tiers'); unknown values fall back to the default plan
 */
class Merchant extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Plan, billing and usage columns are deliberately not fillable: they
     * can only change through forceFill() in trusted code paths, never from
     * request input.
     */
    protected $fillable = [
        'user_id',
        'business_name',
        'business_slug',
        'phone',
        'email',
        'logo_path',
        'country',
        'city',
        'address',
        'timezone',
        'default_currency',
        'default_tax_rate',
        'tax_label',
        'tax_inclusive',
        'onboarding_completed',
        'ai_enabled',
        'ai_extraction_enabled',
        'settings',
    ];

    /** Secrets and internal configuration never leave the server by serialisation. */
    protected $hidden = [
        'meta_credentials',
        'settings',
    ];

    protected $casts = [
        'settings' => 'array',
        'meta_credentials' => 'encrypted:array',
        'subscription_expires_at' => 'datetime',
        'ai_messages_reset_at' => 'datetime',
        'is_active' => 'boolean',
        'onboarding_completed' => 'boolean',
        'ai_enabled' => 'boolean',
        'ai_extraction_enabled' => 'boolean',
        'ai_monthly_messages_count' => 'integer',
        'ai_extra_credits' => 'integer',
        'default_tax_rate' => 'decimal:2',
        'tax_inclusive' => 'boolean',
    ];

    public const DEFAULT_TIMEZONE = 'Europe/Belgrade';

    // ─── Relationships ────────────────────────────

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Everyone who works in this shop: the owner and their agents. */
    public function team(): Builder
    {
        return User::query()->where(fn ($q) => $q->where('merchant_id', $this->id)->orWhere('id', $this->user_id));
    }

    /** @return HasMany<User, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(User::class, 'merchant_id');
    }

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<ProductVariant, $this> */
    public function productVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** @return HasMany<Courier, $this> */
    public function couriers(): HasMany
    {
        return $this->hasMany(Courier::class);
    }

    /** @return HasMany<CourierSettlement, $this> */
    public function settlements(): HasMany
    {
        return $this->hasMany(CourierSettlement::class);
    }

    /** @return HasMany<OrderForm, $this> */
    public function orderForms(): HasMany
    {
        return $this->hasMany(OrderForm::class);
    }

    /** @return HasMany<Tag, $this> */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /** @return HasMany<ReplyTemplate, $this> */
    public function replyTemplates(): HasMany
    {
        return $this->hasMany(ReplyTemplate::class);
    }

    /** @return HasMany<ScheduledMessage, $this> */
    public function scheduledMessages(): HasMany
    {
        return $this->hasMany(ScheduledMessage::class);
    }

    /** @return HasMany<FollowUpSequence, $this> */
    public function followUpSequences(): HasMany
    {
        return $this->hasMany(FollowUpSequence::class);
    }

    /** @return HasMany<Coupon, $this> */
    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @return HasMany<OrderReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    /** @return HasMany<CsatSurvey, $this> */
    public function csatSurveys(): HasMany
    {
        return $this->hasMany(CsatSurvey::class);
    }

    /** @return HasMany<ActivityLog, $this> */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /** @return HasMany<DemandForecast, $this> */
    public function forecasts(): HasMany
    {
        return $this->hasMany(DemandForecast::class);
    }

    /** @return HasMany<Channel, $this> */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    /** @return HasMany<AiRun, $this> */
    public function aiRuns(): HasMany
    {
        return $this->hasMany(AiRun::class);
    }

    // ─── Plan & entitlements ──────────────────────

    public function entitlements(): Entitlements
    {
        return Entitlements::for($this);
    }

    public function hasFeature(string $feature): bool
    {
        return $this->entitlements()->has($feature);
    }

    public function isSubscriptionActive(): bool
    {
        return (bool) $this->is_active
            && ($this->subscription_expires_at === null || $this->subscription_expires_at->isFuture());
    }

    /** The current date stamp (Ymd) for a shop, in its own time zone. */
    public static function dateStamp(?int $merchantId): string
    {
        $tz = $merchantId ? static::withTrashed()->find($merchantId)?->timezone() : null;

        return now($tz ?? config('app.timezone'))->format('Ymd');
    }

    public function timezone(): string
    {
        return $this->timezone ?: self::DEFAULT_TIMEZONE;
    }

    public function currency(): string
    {
        return $this->default_currency ?: 'EUR';
    }

    // ─── AI credits ───────────────────────────────

    public function resetAiCounterIfNewMonth(): void
    {
        $resetAt = $this->ai_messages_reset_at;
        // The allowance renews on the 1st in the shop's own time zone.
        $monthStart = now($this->timezone())->startOfMonth()->utc();

        if ($resetAt === null || $resetAt->lt($monthStart)) {
            $this->forceFill([
                'ai_monthly_messages_count' => 0,
                'ai_messages_reset_at' => $monthStart,
            ])->save();
        }
    }

    /**
     * Whether an AI auto-reply may be sent now: plan feature, merchant
     * toggle and remaining credits.
     */
    public function canSendAiReply(): bool
    {
        return $this->hasFeature('ai_chat')
            && $this->ai_enabled
            && $this->entitlements()->hasAiCredits();
    }

    /** Whether background AI extraction may run for this merchant now. */
    public function canRunAiExtraction(): bool
    {
        return $this->hasFeature('ai_extraction')
            && $this->ai_extraction_enabled !== false
            && $this->entitlements()->hasAiCredits();
    }

    /**
     * Atomically consume AI credits: the monthly allowance first, then
     * purchased extra credits. Returns false if nothing was left.
     */
    public function consumeAiCredits(int $amount = 1): bool
    {
        $this->resetAiCounterIfNewMonth();
        $limit = $this->entitlements()->aiCreditsLimit();

        $consumed = DB::transaction(function () use ($amount, $limit) {
            $fresh = static::whereKey($this->id)->lockForUpdate()->first();

            if ($limit === null || $fresh->ai_monthly_messages_count + $amount <= $limit) {
                $fresh->increment('ai_monthly_messages_count', $amount);

                return true;
            }

            if ($fresh->ai_extra_credits >= $amount) {
                $fresh->decrement('ai_extra_credits', $amount);

                return true;
            }

            return false;
        });

        $this->refresh();

        if ($consumed && $limit) {
            $this->notifyQuotaThresholds($limit);
        }

        return $consumed;
    }

    private function notifyQuotaThresholds(int $limit): void
    {
        $used = $this->ai_monthly_messages_count;
        $owner = $this->owner;
        if (! $owner) {
            return;
        }

        if ($used === (int) ceil($limit * 0.8)) {
            $owner->notify(new AiQuotaWarning($this, 80));
        } elseif ($used === $limit) {
            $owner->notify(new AiQuotaWarning($this, 100));
        }
    }
}
