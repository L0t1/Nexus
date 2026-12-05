<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function conversationOn(Channel $channel, string $customerId = '38344111222', ?\DateTimeInterface $lastInbound = null): Conversation
    {
        $contact = Contact::withoutGlobalScopes()->create([
            'merchant_id' => $channel->merchant_id, 'platform' => $channel->platform, 'external_id' => $customerId, 'name' => 'Arta',
        ]);

        return Conversation::withoutGlobalScopes()->create([
            'merchant_id' => $channel->merchant_id, 'channel_id' => $channel->id, 'contact_id' => $contact->id,
            'platform' => $channel->platform, 'external_thread_id' => $customerId, 'last_inbound_at' => $lastInbound ?? now(),
        ]);
    }

    public function test_replies_are_sent_with_the_channels_own_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp', ['external_id' => '555']);
        $conversation = $this->conversationOn($channel);

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Hello!'])->assertRedirect();

        $message = Message::where('direction', 'outbound')->firstOrFail();
        $this->assertSame('sent', $message->status);
        $this->assertSame('wamid.OUT', $message->external_message_id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/555/messages')
            && $r->hasHeader('Authorization', 'Bearer wa-token-'.$merchant->id)
            && $r['to'] === '38344111222');
    }

    public function test_a_disconnected_channel_never_falls_back_to_other_credentials(): void
    {
        Http::fake();
        config(['services.whatsapp.token' => 'PLATFORM-TOKEN']);
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp', ['is_active' => false]);
        $conversation = $this->conversationOn($channel);

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Hello!']);

        $message = Message::where('direction', 'outbound')->firstOrFail();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('disconnected', $message->error);
        Http::assertNothingSent();
    }

    public function test_permanent_provider_errors_fail_the_message_and_flag_the_channel(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 401)]);
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');
        $conversation = $this->conversationOn($channel);

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Hello!']);

        $this->assertSame('failed', Message::where('direction', 'outbound')->value('status'));
        $this->assertSame('action_required', $channel->fresh()->status);
    }

    public function test_failed_messages_can_be_retried(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.RETRY']]])]);
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');
        $conversation = $this->conversationOn($channel);
        $message = Message::create(['conversation_id' => $conversation->id, 'channel_id' => $channel->id, 'direction' => 'outbound', 'type' => 'text', 'body' => 'x', 'status' => 'failed', 'error' => 'timeout']);

        $this->actingAs($owner)->post("/inbox/messages/{$message->id}/retry")->assertRedirect();

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertNull($message->fresh()->error);
    }

    public function test_a_reply_outside_the_whatsapp_window_fails_with_a_clear_reason(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400)]);
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');
        $conversation = $this->conversationOn($channel, lastInbound: now()->subHours(30));

        $this->actingAs($owner)->get("/inbox/{$conversation->id}")
            ->assertInertia(fn ($page) => $page->where('replyWindow.open', false));

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Still there?']);

        $message = Message::where('direction', 'outbound')->firstOrFail();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('24 hours', $message->error);
        $this->assertTrue($channel->fresh()->is_active, 'a closed window is not a broken connection');
    }

    public function test_other_merchants_cannot_retry_messages_or_read_media(): void
    {
        Http::fake();
        [, $merchant] = $this->merchantWithOwner();
        [$intruder] = $this->merchantWithOwner();
        $conversation = $this->conversationOn($this->channelFor($merchant, 'whatsapp'));
        $message = Message::create([
            'conversation_id' => $conversation->id, 'channel_id' => $conversation->channel_id, 'contact_id' => $conversation->contact_id,
            'direction' => 'outbound', 'type' => 'image', 'status' => 'failed', 'media' => ['whatsapp_media_id' => 'm1'],
        ]);

        $this->actingAs($intruder)->post("/inbox/messages/{$message->id}/retry")->assertNotFound();
        $this->actingAs($intruder)->get("/inbox/media/{$message->id}")->assertNotFound();
        $this->assertSame('failed', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_manual_conversations_record_replies_without_sending(): void
    {
        Http::fake();
        [$owner, $merchant] = $this->merchantWithOwner();
        $contact = Contact::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'platform' => 'manual', 'name' => 'Walk-in']);
        $conversation = Conversation::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'contact_id' => $contact->id, 'platform' => 'manual']);

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Noted'])->assertRedirect();

        $this->assertSame('logged', Message::where('direction', 'outbound')->value('status'));
        Http::assertNothingSent();
    }

    public function test_order_notifications_respect_the_24_hour_window(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.N']]])]);
        [, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');

        $fresh = $this->conversationOn($channel, '1001', now()->subHour());
        $stale = $this->conversationOn($channel, '1002', now()->subDays(2));

        $orderFresh = Order::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'conversation_id' => $fresh->id, 'contact_id' => $fresh->contact_id, 'customer_name' => 'A', 'customer_phone' => '+1001']);
        $orderStale = Order::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'conversation_id' => $stale->id, 'contact_id' => $stale->contact_id, 'customer_name' => 'B', 'customer_phone' => '+1002']);

        $service = app(NotificationService::class);
        $this->assertSame('sent', $service->sendOrderNotification($orderFresh, 'dispatched'));
        $this->assertSame('skipped', $service->sendOrderNotification($orderStale, 'dispatched'));

        $this->assertSame(1, Message::where('direction', 'outbound')->count());
        $this->assertTrue(OrderEvent::where('order_id', $orderStale->id)->where('type', 'notification_skipped')->exists());
    }

    public function test_telegram_updates_require_the_bot_secret(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'telegram', ['webhook_key' => 'KEY123']);

        $update = ['update_id' => 1, 'message' => [
            'message_id' => 10, 'date' => time(), 'text' => 'Hi there',
            'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'is_bot' => false, 'first_name' => 'Blerta'],
        ]];

        $this->postJson('/api/webhooks/telegram/KEY123', $update)->assertForbidden();
        $this->postJson('/api/webhooks/telegram/KEY123', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        $this->postJson('/api/webhooks/telegram/KEY123', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'tg-secret-'.$merchant->id])->assertOk();
        $this->postJson('/api/webhooks/telegram/KEY123', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'tg-secret-'.$merchant->id])->assertOk();

        $this->assertSame(1, Message::count());
        $this->assertSame('Blerta', Contact::withoutGlobalScopes()->where('external_id', '4242')->value('name'));
    }

    public function test_telegram_group_messages_are_ignored(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $this->channelFor($merchant, 'telegram', ['webhook_key' => 'KEY123']);

        $this->postJson('/api/webhooks/telegram/KEY123', ['update_id' => 2, 'message' => [
            'message_id' => 11, 'date' => time(), 'text' => 'group chatter',
            'chat' => ['id' => -100, 'type' => 'group'], 'from' => ['id' => 1, 'is_bot' => false, 'first_name' => 'X'],
        ]], ['X-Telegram-Bot-Api-Secret-Token' => 'tg-secret-'.$merchant->id])->assertOk();

        $this->assertSame(0, Message::count());
    }
}
