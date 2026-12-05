<?php

namespace Tests\Concerns;

use App\Models\Channel;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Str;

trait CreatesMerchants
{
    /**
     * @return array{0: User, 1: Merchant}
     */
    protected function merchantWithOwner(string $tier = 'pro', array $attributes = []): array
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $merchant = new Merchant(array_merge([
            'user_id' => $user->id,
            'business_name' => 'Shop '.Str::random(5),
            'business_slug' => 'shop-'.Str::lower(Str::random(8)),
            'timezone' => 'Europe/Belgrade',
            'onboarding_completed' => true,
        ], $attributes));
        $merchant->forceFill([
            'subscription_tier' => $tier,
            'subscription_expires_at' => now()->addMonth(),
            'is_active' => true,
        ])->save();

        return [$user->fresh(), $merchant->fresh()];
    }

    protected function agentFor(Merchant $merchant): User
    {
        $agent = User::factory()->create(['merchant_id' => $merchant->id]);
        $agent->assignRole('agent');

        return $agent;
    }

    protected function channelFor(Merchant $merchant, string $platform = 'whatsapp', array $attributes = []): Channel
    {
        $channel = new Channel;
        $channel->forceFill(array_merge([
            'merchant_id' => $merchant->id,
            'platform' => $platform,
            'external_id' => (string) random_int(100000000, 999999999),
            'label' => ucfirst($platform).' test',
            'credentials' => match ($platform) {
                'whatsapp' => ['whatsapp_token' => 'wa-token-'.$merchant->id],
                'facebook' => ['page_token' => 'page-token-'.$merchant->id],
                'instagram' => ['instagram_token' => 'page-token-'.$merchant->id],
                'telegram' => ['bot_token' => '123456:'.str_repeat('a', 35), 'webhook_secret' => 'tg-secret-'.$merchant->id],
                default => null,
            },
            'is_active' => true,
            'status' => 'connected',
            'connected_at' => now(),
        ], $attributes))->save();

        return $channel;
    }
}
