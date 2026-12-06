<?php

namespace App\Support;

use App\Enums\Platform;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;

/**
 * Central plan and entitlement logic. Read config/plans.php for the plans.
 *
 * Everything that grants or denies access because of the merchant's plan
 * goes through this class, so backend enforcement and the props sent to the
 * frontend can never disagree.
 */
class Entitlements
{
    public const TIERS = ['starter', 'pro', 'ultimate'];

    public function __construct(private Merchant $merchant) {}

    public static function for(Merchant $merchant): self
    {
        return new self($merchant);
    }

    public static function tierConfig(string $tier): array
    {
        return config("plans.tiers.{$tier}") ?? config('plans.tiers.'.config('plans.default'));
    }

    /**
     * The tier that is actually in force: an expired or inactive
     * subscription falls back to the default (free) tier.
     */
    public function effectiveTier(): string
    {
        $tier = $this->merchant->subscription_tier;

        if (! in_array($tier, self::TIERS, true)) {
            return config('plans.default');
        }

        if (! $this->merchant->isSubscriptionActive()) {
            return config('plans.default');
        }

        return $tier;
    }

    public function features(): array
    {
        return self::tierConfig($this->effectiveTier())['features'];
    }

    public function has(string $feature): bool
    {
        return in_array($feature, $this->features(), true);
    }

    /** @return int|null null = unlimited */
    public function limit(string $key): ?int
    {
        $limits = self::tierConfig($this->effectiveTier())['limits'];

        return array_key_exists($key, $limits) ? $limits[$key] : 0;
    }

    public function ordersThisMonth(): int
    {
        $start = now($this->merchant->timezone())->startOfMonth()->utc();

        // Confirmed orders count, including ones later cancelled or deleted.
        // Drafts (such as AI suggestions) do not count until confirmed.
        return $this->merchant->orders()->withTrashed()->where('confirmed_at', '>=', $start)->count();
    }

    public function canCreateOrder(): bool
    {
        $limit = $this->limit('orders_per_month');

        return $limit === null || $this->ordersThisMonth() < $limit;
    }

    public function channelCount(): int
    {
        $countable = array_map(fn (Platform $p) => $p->value, array_filter(Platform::cases(), fn (Platform $p) => $p->countsTowardLimit()));

        return $this->merchant->channels()->withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $this->merchant->id)
            ->where('is_active', true)
            ->whereIn('platform', $countable)
            ->count();
    }

    public function canAddChannel(): bool
    {
        $limit = $this->limit('channels');

        return $limit === null || $this->channelCount() < $limit;
    }

    public function teamCount(): int
    {
        return User::where('merchant_id', $this->merchant->id)
            ->where('id', '!=', $this->merchant->user_id)
            ->count() + 1;
    }

    public function canAddTeamMember(): bool
    {
        $limit = $this->limit('team_members');

        return $limit === null || $this->teamCount() < $limit;
    }

    public function aiCreditsLimit(): ?int
    {
        return $this->limit('ai_credits_per_month');
    }

    public function aiCreditsUsed(): int
    {
        $this->merchant->resetAiCounterIfNewMonth();

        return (int) $this->merchant->ai_monthly_messages_count;
    }

    /** @return int|null null = unlimited */
    public function aiCreditsRemaining(): ?int
    {
        $limit = $this->aiCreditsLimit();
        if ($limit === null) {
            return null;
        }

        return max(0, $limit - $this->aiCreditsUsed()) + (int) $this->merchant->ai_extra_credits;
    }

    public function hasAiCredits(int $needed = 1): bool
    {
        $remaining = $this->aiCreditsRemaining();

        return $remaining === null || $remaining >= $needed;
    }

    /**
     * Everything the frontend needs to show plan state. The frontend only
     * uses this for display; every check is repeated on the server.
     */
    public function toArray(): array
    {
        $tier = $this->effectiveTier();
        $config = self::tierConfig($tier);

        return [
            'tier' => $tier,
            'subscribed_tier' => $this->merchant->subscription_tier,
            'name' => $config['name'],
            'is_active' => $this->merchant->isSubscriptionActive(),
            'expires_at' => $this->merchant->subscription_expires_at?->toISOString(),
            'features' => $config['features'],
            'limits' => $config['limits'],
            'usage' => [
                'orders_per_month' => $this->ordersThisMonth(),
                'channels' => $this->channelCount(),
                'team_members' => $this->teamCount(),
                'ai_credits_per_month' => $this->aiCreditsUsed(),
                'ai_extra_credits' => (int) $this->merchant->ai_extra_credits,
            ],
        ];
    }

    public static function catalogue(): array
    {
        return collect(config('plans.tiers'))->map(fn ($t, $key) => [
            'key' => $key,
            'name' => $t['name'],
            'price_eur' => $t['price_eur'],
            'features' => $t['features'],
            'limits' => $t['limits'],
        ])->values()->all();
    }
}
