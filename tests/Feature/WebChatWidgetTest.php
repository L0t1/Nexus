<?php

namespace Tests\Feature;

use App\Channels\ChannelConnector;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class WebChatWidgetTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function setUpChat(array $origins = ['https://shop.example']): array
    {
        Queue::fake();
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = app(ChannelConnector::class)->enableWebChat($merchant);
        $channel->forceFill(['settings' => [...$channel->settings, 'allowed_origins' => $origins]])->save();

        return [$owner, $merchant, $channel->fresh()];
    }

    public function test_config_is_only_served_to_allowed_origins(): void
    {
        [, , $channel] = $this->setUpChat();

        $this->getJson("/api/widget/{$channel->webhook_key}/config", ['Origin' => 'https://shop.example'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://shop.example')
            ->assertJsonMissingPath('allowed_origins');

        $this->getJson("/api/widget/{$channel->webhook_key}/config", ['Origin' => 'https://evil.example'])->assertForbidden();
        $this->getJson('/api/widget/not-a-key/config')->assertForbidden();
    }

    public function test_a_visitor_can_chat_and_receive_replies(): void
    {
        [$owner, , $channel] = $this->setUpChat();
        $base = "/api/widget/{$channel->webhook_key}";
        $origin = ['Origin' => 'https://shop.example'];

        $token = $this->postJson("{$base}/session", [], $origin)->assertOk()->json('visitor_token');
        $headers = $origin + ['X-Visitor-Token' => $token];

        $this->postJson("{$base}/messages", ['body' => 'Is this in stock?', 'client_id' => 'c1', 'name' => 'Dren', 'phone' => '+383 44 555 666'], $headers)->assertCreated();
        // Retrying the same client message does not duplicate it.
        $this->postJson("{$base}/messages", ['body' => 'Is this in stock?', 'client_id' => 'c1', 'name' => 'Dren'], $headers)->assertOk();

        $conversation = Conversation::withoutGlobalScopes()->where('platform', 'webchat')->firstOrFail();
        $this->assertSame('Dren', $conversation->contact->name);
        $this->assertSame('+38344555666', $conversation->contact->phone);
        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->count());

        $this->actingAs($owner)->post("/inbox/{$conversation->id}/reply", ['body' => 'Yes, it is!']);
        $this->assertSame('sent', Message::where('direction', 'outbound')->value('status'));

        $messages = $this->getJson("{$base}/messages", $headers)->assertOk()->json('messages');
        $this->assertSame(['visitor', 'business'], array_column($messages, 'from'));
        $this->assertSame('Yes, it is!', $messages[1]['body']);
    }

    public function test_a_visitor_can_send_a_photo_that_stays_private(): void
    {
        Storage::fake('local');
        [$owner, $merchant, $channel] = $this->setUpChat();
        [$otherOwner] = $this->merchantWithOwner();
        $base = "/api/widget/{$channel->webhook_key}";
        $origin = ['Origin' => 'https://shop.example'];
        $token = $this->postJson("{$base}/session", [], $origin)->json('visitor_token');
        $headers = $origin + ['X-Visitor-Token' => $token];

        // Only images, and not without a visitor session.
        $this->post("{$base}/attachments", ['image' => UploadedFile::fake()->create('x.svg', 5, 'image/svg+xml'), 'client_id' => 'p0', 'name' => 'Dren'], $headers + ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->post("{$base}/attachments", ['image' => UploadedFile::fake()->image('a.jpg'), 'client_id' => 'p0', 'name' => 'Dren'], $origin + ['Accept' => 'application/json'])
            ->assertUnauthorized();

        $this->post("{$base}/attachments", ['image' => UploadedFile::fake()->image('a.jpg', 800, 600), 'client_id' => 'p1', 'name' => 'Dren'], $headers + ['Accept' => 'application/json'])
            ->assertCreated();
        $message = Message::where('type', 'image')->sole();
        $this->assertStringStartsWith("webchat/{$merchant->id}/", $message->media['path']);
        Storage::disk('local')->assertExists($message->media['path']);
        $this->assertFalse(Storage::disk('public')->exists($message->media['path']), 'never on the public disk');

        // Staff see it in the inbox; another shop does not.
        $this->actingAs($owner)->get("/inbox/media/{$message->id}")->assertOk();
        $this->actingAs($otherOwner)->get("/inbox/media/{$message->id}")->assertNotFound();
        auth()->logout();

        // The visitor gets a signed link; without the signature there is nothing.
        $url = collect($this->getJson("{$base}/messages", $headers)->json('messages'))->firstWhere('type', 'image')['image_url'];
        $this->assertNotNull($url);
        $this->get($url)->assertOk();
        $this->get(strtok($url, '?'))->assertForbidden();
    }

    public function test_visitors_cannot_read_each_others_messages(): void
    {
        [, , $channel] = $this->setUpChat();
        $base = "/api/widget/{$channel->webhook_key}";

        $a = $this->postJson("{$base}/session")->json('visitor_token');
        $b = $this->postJson("{$base}/session")->json('visitor_token');

        $this->postJson("{$base}/messages", ['body' => 'Private A', 'client_id' => 'a1', 'name' => 'A'], ['X-Visitor-Token' => $a])->assertCreated();

        $this->assertSame([], $this->getJson("{$base}/messages", ['X-Visitor-Token' => $b])->json('messages'));
        $this->getJson("{$base}/messages")->assertStatus(401);
    }

    public function test_sending_is_rate_limited(): void
    {
        [, , $channel] = $this->setUpChat();
        $base = "/api/widget/{$channel->webhook_key}";
        $token = $this->postJson("{$base}/session")->json('visitor_token');

        foreach (range(1, 12) as $i) {
            $this->postJson("{$base}/messages", ['body' => "m{$i}", 'client_id' => "c{$i}", 'name' => 'X'], ['X-Visitor-Token' => $token])->assertCreated();
        }

        $this->postJson("{$base}/messages", ['body' => 'too many', 'client_id' => 'c13', 'name' => 'X'], ['X-Visitor-Token' => $token])->assertStatus(429);
    }

    public function test_a_disabled_chat_answers_nothing(): void
    {
        [, , $channel] = $this->setUpChat();
        $channel->forceFill(['is_active' => false])->save();

        $this->getJson("/api/widget/{$channel->webhook_key}/config")->assertForbidden();
    }
}
