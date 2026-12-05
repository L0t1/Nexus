<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class MetaWebhookTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.app_secret' => 'test-secret', 'services.meta.verify_token' => 'verify-me']);
        Queue::fake();
    }

    private function postSigned(array $payload, ?string $secret = 'test-secret')
    {
        $body = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/api/webhooks/meta', [], [], [], $headers, $body);
    }

    private function whatsappPayload(string $phoneNumberId, string $messageId, string $text = 'Hello, I want a hoodie'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['phone_number_id' => $phoneNumberId],
            'contacts' => [['wa_id' => '38344111222', 'profile' => ['name' => 'Arta']]],
            'messages' => [['from' => '38344111222', 'id' => $messageId, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    public function test_verification_handshake(): void
    {
        $this->get('/api/webhooks/meta?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=42')
            ->assertOk()->assertSee('42');
        $this->get('/api/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')
            ->assertForbidden();
    }

    public function test_requests_are_refused_when_the_app_secret_is_missing(): void
    {
        config(['services.meta.app_secret' => null]);

        $this->postSigned(['object' => 'page', 'entry' => []], '')->assertStatus(503);
    }

    public function test_invalid_or_missing_signatures_are_rejected(): void
    {
        $this->postSigned(['object' => 'page', 'entry' => []], 'wrong-secret')->assertForbidden();
        $this->postSigned(['object' => 'page', 'entry' => []], null)->assertForbidden();
    }

    public function test_a_whatsapp_message_is_stored_once_even_when_redelivered(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp', ['external_id' => '1111']);

        $payload = $this->whatsappPayload('1111', 'wamid.ABC');
        $this->postSigned($payload)->assertOk();
        $this->postSigned($payload)->assertOk();

        $this->assertSame(1, Message::where('external_message_id', 'wamid.ABC')->count());

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($merchant->id, $conversation->merchant_id);
        $this->assertSame($channel->id, $conversation->channel_id);
        $this->assertSame('Arta', $conversation->contact->name);
        $this->assertSame('+38344111222', $conversation->contact->phone);
        $this->assertNotNull($conversation->last_inbound_at);
        $this->assertSame(1, $conversation->unread_count);
    }

    public function test_messages_for_unknown_or_disconnected_numbers_are_dropped(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $this->channelFor($merchant, 'whatsapp', ['external_id' => '2222', 'is_active' => false]);

        $this->postSigned($this->whatsappPayload('2222', 'wamid.X'))->assertOk();
        $this->postSigned($this->whatsappPayload('9999', 'wamid.Y'))->assertOk();

        $this->assertSame(0, Message::count());
    }

    public function test_status_receipts_only_touch_messages_of_the_receiving_channel(): void
    {
        [, $merchantA] = $this->merchantWithOwner();
        [, $merchantB] = $this->merchantWithOwner();
        $channelA = $this->channelFor($merchantA, 'whatsapp', ['external_id' => '1111']);
        $channelB = $this->channelFor($merchantB, 'whatsapp', ['external_id' => '2222']);

        $this->postSigned($this->whatsappPayload('1111', 'wamid.A1'));
        $this->postSigned($this->whatsappPayload('2222', 'wamid.B1'));

        $convB = Conversation::withoutGlobalScopes()->where('channel_id', $channelB->id)->first();
        $outB = Message::create(['conversation_id' => $convB->id, 'channel_id' => $channelB->id, 'direction' => 'outbound', 'type' => 'text', 'body' => 'hi', 'status' => 'sent', 'external_message_id' => 'wamid.SAME']);

        // A receipt arriving for channel A must not change channel B's message with the same id.
        $this->postSigned(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '1111'],
            'statuses' => [['id' => 'wamid.SAME', 'status' => 'read']],
        ]]]]]])->assertOk();

        $this->assertSame('sent', $outB->fresh()->status);

        $this->postSigned(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '2222'],
            'statuses' => [['id' => 'wamid.SAME', 'status' => 'delivered']],
        ]]]]]])->assertOk();

        $this->assertSame('delivered', $outB->fresh()->status);

        // Receipts never move a message backwards.
        $this->postSigned(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '2222'],
            'statuses' => [['id' => 'wamid.SAME', 'status' => 'sent']],
        ]]]]]])->assertOk();

        $this->assertSame('delivered', $outB->fresh()->status);
    }

    public function test_messenger_messages_and_echoes(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $this->channelFor($merchant, 'facebook', ['external_id' => 'PAGE1']);

        $this->postSigned(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [
            ['sender' => ['id' => 'PSID1'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_1', 'text' => 'Do you have size M?']],
            ['sender' => ['id' => 'PAGE1'], 'recipient' => ['id' => 'PSID1'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_2', 'text' => 'echo', 'is_echo' => true]],
            ['sender' => ['id' => 'PSID1'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_3', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example/img.jpg']]]]],
        ]]]])->assertOk();

        $this->assertSame(['m_1', 'm_3'], Message::orderBy('id')->pluck('external_message_id')->all());
        $image = Message::where('external_message_id', 'm_3')->first();
        $this->assertSame('image', $image->type);
        $this->assertSame('https://cdn.example/img.jpg', $image->media['url']);
    }

    public function test_whatsapp_media_is_served_through_the_proxy_not_exposed(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $this->channelFor($merchant, 'whatsapp', ['external_id' => '1111']);

        $payload = $this->whatsappPayload('1111', 'wamid.IMG');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => '38344111222', 'id' => 'wamid.IMG', 'timestamp' => (string) time(), 'type' => 'image',
            'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'This one'],
        ];
        $this->postSigned($payload)->assertOk();

        $message = Message::where('external_message_id', 'wamid.IMG')->firstOrFail();
        $this->assertSame('/inbox/media/'.$message->id, $message->media['url']);
        $this->assertSame('MEDIA1', $message->media['whatsapp_media_id']);
        $this->assertSame('This one', $message->body);

        Http::fake([
            'graph.facebook.com/*/MEDIA1*' => Http::response(['url' => 'https://lookaside.example/media', 'mime_type' => 'image/jpeg']),
            'lookaside.example/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $this->actingAs($owner)->get('/inbox/media/'.$message->id)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        [$other] = $this->merchantWithOwner();
        $this->actingAs($other)->get('/inbox/media/'.$message->id)->assertNotFound();
    }
}
