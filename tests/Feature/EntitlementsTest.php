<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class EntitlementsTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    public function test_every_tier_has_a_feature_set(): void
    {
        foreach (['starter', 'pro', 'ultimate'] as $tier) {
            [, $merchant] = $this->merchantWithOwner($tier);
            $this->assertContains('inbox', $merchant->entitlements()->features(), $tier);
        }
    }

    public function test_an_expired_subscription_falls_back_to_starter(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $merchant->forceFill(['subscription_expires_at' => now()->subDay()])->save();

        $this->assertSame('starter', $merchant->entitlements()->effectiveTier());
        $this->assertFalse($merchant->hasFeature('broadcasts'));
    }

    public function test_feature_middleware_blocks_routes_outside_the_plan(): void
    {
        [$owner] = $this->merchantWithOwner('starter');

        $this->actingAs($owner)->get('/broadcasts')->assertRedirect();
        $this->actingAs($owner)->get('/inbox')->assertOk();
    }

    public function test_monthly_order_limit_is_enforced(): void
    {
        config(['plans.tiers.starter.limits.orders_per_month' => 2]);
        [$owner, $merchant] = $this->merchantWithOwner('starter');

        foreach (range(1, 2) as $i) {
            Order::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'customer_name' => "C{$i}", 'customer_phone' => '+38344000000', 'fulfillment_status' => 'confirmed', 'confirmed_at' => now()]);
        }

        $this->actingAs($owner)->post('/orders', [
            'customer_name' => 'Third',
            'customer_phone' => '+38344111222',
            'shipping_city' => 'Prishtina',
            'shipping_street' => 'Main 1',
            'payment_method' => 'cod',
            'items' => [['name' => 'Hoodie', 'qty' => 1, 'price' => 10]],
        ])->assertSessionHasErrors('limit');

        $this->assertSame(2, Order::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
    }

    public function test_team_member_limit_is_enforced(): void
    {
        config(['plans.tiers.pro.limits.team_members' => 2]);
        [$owner, $merchant] = $this->merchantWithOwner('pro');
        $this->agentFor($merchant);

        $this->actingAs($owner)->post('/settings/agents', [
            'name' => 'Too many',
            'email' => 'extra@example.com',
            'password' => 'a-Strong-passw0rd',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'extra@example.com']);
    }

    public function test_ai_credits_are_consumed_from_allowance_then_extra(): void
    {
        config(['plans.tiers.pro.limits.ai_credits_per_month' => 1]);
        [, $merchant] = $this->merchantWithOwner('pro');
        $merchant->forceFill(['ai_extra_credits' => 1])->save();

        $this->assertTrue($merchant->consumeAiCredits());
        $this->assertTrue($merchant->consumeAiCredits());
        $this->assertFalse($merchant->consumeAiCredits());
        $this->assertSame(0, $merchant->fresh()->ai_extra_credits);
    }
}
