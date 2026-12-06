<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class PlanCommandTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    public function test_a_plan_is_set_with_an_end_date_and_logged(): void
    {
        [, $merchant] = $this->merchantWithOwner('starter');

        $this->artisan('nexus:plan', ['merchant' => $merchant->business_slug, 'tier' => 'ultimate', '--months' => 3])->assertSuccessful();

        $merchant->refresh();
        $this->assertSame('ultimate', $merchant->entitlements()->effectiveTier());
        $this->assertTrue($merchant->subscription_expires_at->between(now()->addMonths(3)->subMinute(), now()->addMonths(3)->addMinute()));
        $this->assertDatabaseHas('activity_logs', ['merchant_id' => $merchant->id, 'action' => 'plan.changed']);
    }

    public function test_bad_input_changes_nothing(): void
    {
        [, $merchant] = $this->merchantWithOwner('pro');

        $this->artisan('nexus:plan', ['merchant' => (string) $merchant->id, 'tier' => 'platinum'])->assertFailed();
        $this->artisan('nexus:plan', ['merchant' => (string) $merchant->id, 'tier' => 'starter', '--until' => '2020-01-01'])->assertFailed();
        $this->artisan('nexus:plan', ['merchant' => 'no-such-shop', 'tier' => 'pro'])->assertFailed();

        $this->assertSame('pro', $merchant->fresh()->subscription_tier);
    }
}
