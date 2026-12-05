<?php

namespace Tests\Feature;

use App\Models\Channel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class ChannelConnectionTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.app_id' => 'APP1', 'services.meta.app_secret' => 'secret', 'services.meta.graph_version' => 'v26.0']);
    }

    private function fakeEmbeddedSignup(array $grantedWabas = ['111']): void
    {
        Http::fake([
            'graph.facebook.com/v26.0/oauth/access_token*' => Http::response(['access_token' => 'BISU-TOKEN']),
            'graph.facebook.com/v26.0/debug_token*' => Http::response(['data' => [
                'app_id' => 'APP1', 'is_valid' => true,
                'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => $grantedWabas]],
            ]]),
            'graph.facebook.com/v26.0/111/phone_numbers*' => Http::response(['data' => [
                ['id' => '222', 'display_phone_number' => '+383 44 000 000', 'verified_name' => 'Arta Shop'],
            ]]),
            'graph.facebook.com/v26.0/111/subscribed_apps' => Http::response(['success' => true]),
            'graph.facebook.com/v26.0/222/register' => Http::response(['success' => true]),
        ]);
    }

    public function test_embedded_signup_stores_a_verified_number_with_its_own_token(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $this->fakeEmbeddedSignup();

        $this->actingAs($owner)->postJson('/auth/whatsapp/callback', ['code' => 'CODE', 'waba_id' => '111', 'phone_number_id' => '222'])
            ->assertOk()
            ->assertJsonMissingPath('channel.credentials');

        $channel = Channel::withoutGlobalScopes()->where('external_id', '222')->firstOrFail();
        $this->assertSame($merchant->id, $channel->merchant_id);
        $this->assertSame('BISU-TOKEN', $channel->credentials['whatsapp_token']);
        $this->assertSame('connected', $channel->status);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '111/subscribed_apps'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '222/register') && strlen($r['pin']) === 6);
    }

    public function test_embedded_signup_rejects_an_account_the_token_cannot_access(): void
    {
        [$owner] = $this->merchantWithOwner();
        $this->fakeEmbeddedSignup(['999']);

        $this->actingAs($owner)->postJson('/auth/whatsapp/callback', ['code' => 'CODE', 'waba_id' => '111', 'phone_number_id' => '222'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'That WhatsApp Business Account was not shared with Nexus during signup.']);

        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
    }

    public function test_embedded_signup_requires_a_code(): void
    {
        [$owner] = $this->merchantWithOwner();

        $this->actingAs($owner)->postJson('/auth/whatsapp/callback', ['phone_number_id' => '123'])->assertStatus(422);
        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
    }

    public function test_an_account_connected_to_another_merchant_cannot_be_taken_over(): void
    {
        [, $merchantA] = $this->merchantWithOwner();
        [$ownerB] = $this->merchantWithOwner();
        $this->channelFor($merchantA, 'whatsapp', ['external_id' => '222']);
        $this->fakeEmbeddedSignup();

        $this->actingAs($ownerB)->postJson('/auth/whatsapp/callback', ['code' => 'CODE', 'waba_id' => '111', 'phone_number_id' => '222'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This account is already connected to another Nexus workspace. Disconnect it there first.']);
    }

    public function test_plan_channel_limit_is_enforced_on_connect(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner('starter');
        $this->channelFor($merchant, 'facebook');
        $this->fakeEmbeddedSignup();

        $response = $this->actingAs($owner)->postJson('/auth/whatsapp/callback', ['code' => 'CODE', 'waba_id' => '111', 'phone_number_id' => '222'])
            ->assertStatus(422);
        $this->assertStringContainsString('Your plan includes 1 connected channel', $response->json('message'));
    }

    public function test_website_chat_does_not_count_toward_the_channel_limit(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner('starter');
        $this->channelFor($merchant, 'facebook');

        $this->actingAs($owner)->post('/channels/webchat')->assertSessionHasNoErrors();

        $this->assertSame(1, $merchant->entitlements()->channelCount());
        $this->assertTrue(Channel::withoutGlobalScopes()->where('platform', 'webchat')->exists());
    }

    public function test_telegram_bot_is_verified_and_webhook_registered_with_a_secret(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner('pro');
        $token = '123456789:'.str_repeat('A', 35);

        Http::fake([
            'api.telegram.org/bot*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 987, 'is_bot' => true, 'first_name' => 'Arta Bot', 'username' => 'arta_bot']]),
            'api.telegram.org/bot*/setWebhook' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $this->actingAs($owner)->post('/channels/telegram', ['bot_token' => $token])->assertSessionHasNoErrors();

        $channel = Channel::withoutGlobalScopes()->where('platform', 'telegram')->firstOrFail();
        $this->assertSame('987', $channel->external_id);
        $this->assertNotEmpty($channel->webhook_key);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook')
            && $r['secret_token'] === $channel->credentials['webhook_secret']
            && str_contains($r['url'], $channel->webhook_key));
    }

    public function test_telegram_is_not_available_on_starter(): void
    {
        [$owner] = $this->merchantWithOwner('starter');

        $this->actingAs($owner)->post('/channels/telegram', ['bot_token' => '1:x'])->assertRedirect();
        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
    }

    public function test_disconnect_keeps_history_and_removes_credentials(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');

        $this->actingAs($owner)->delete("/channels/{$channel->id}")->assertRedirect();

        $channel->refresh();
        $this->assertFalse($channel->is_active);
        $this->assertNull($channel->credentials);
    }

    public function test_agents_cannot_manage_channels(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);

        $this->actingAs($agent)->get('/channels')->assertForbidden();
    }

    public function test_pages_never_receive_credentials(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $this->channelFor($merchant, 'whatsapp');
        $this->channelFor($merchant, 'telegram');

        foreach (['/channels', '/settings', '/subscription', '/dashboard'] as $url) {
            $html = $this->actingAs($owner)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('wa-token-', $html, $url);
            $this->assertStringNotContainsString('tg-secret-', $html, $url);
            $this->assertStringNotContainsString(str_repeat('a', 35), $html, $url);
        }
    }
}
