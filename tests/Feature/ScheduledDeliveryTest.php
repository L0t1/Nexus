<?php

namespace Tests\Feature;

use App\Enums\OrderSource;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\FollowUpLog;
use App\Models\FollowUpSequence;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Product;
use App\Models\ScheduledMessage;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class ScheduledDeliveryTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    }

    private function conversation(Channel $channel, array $attrs = []): Conversation
    {
        $contact = Contact::withoutGlobalScopes()->create([
            'merchant_id' => $channel->merchant_id, 'platform' => $channel->platform,
            'external_id' => (string) random_int(10000000, 99999999), 'name' => 'Arta Berisha',
        ]);

        return Conversation::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $channel->merchant_id, 'channel_id' => $channel->id, 'contact_id' => $contact->id,
            'platform' => $channel->platform, 'external_thread_id' => $contact->external_id,
            'last_inbound_at' => now()->subHours(2), 'last_message_at' => now()->subHours(2),
        ], $attrs));
    }

    private function schedule(Merchant $merchant, Conversation $conversation, array $attrs = []): ScheduledMessage
    {
        return ScheduledMessage::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $merchant->id, 'conversation_id' => $conversation->id,
            'body' => 'Your order ships today', 'scheduled_at' => now()->subMinute(), 'status' => 'pending',
        ], $attrs));
    }

    public function test_due_scheduled_messages_are_sent_once(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $conversation = $this->conversation($this->channelFor($merchant, 'whatsapp'));
        $due = $this->schedule($merchant, $conversation);
        $later = $this->schedule($merchant, $conversation, ['scheduled_at' => now()->addHour()]);

        $this->artisan('messages:send-scheduled')->assertSuccessful();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $due->refresh();
        $this->assertSame('sent', $due->status);
        $this->assertNotNull($due->message_id);
        $this->assertSame('sent', Message::find($due->message_id)->status);
        $this->assertSame('pending', $later->fresh()->status);
        $this->assertSame(1, Message::where('direction', 'outbound')->count());
    }

    public function test_messages_the_platform_would_refuse_are_failed_with_a_reason(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $conversation = $this->conversation($this->channelFor($merchant, 'whatsapp'), ['last_inbound_at' => now()->subHours(30)]);
        $scheduled = $this->schedule($merchant, $conversation);

        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $scheduled->refresh();
        $this->assertSame('failed', $scheduled->status);
        $this->assertStringContainsString('24-hour', $scheduled->error);
        $this->assertSame(0, Message::count());
    }

    public function test_scheduling_past_the_reply_window_is_refused(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $conversation = $this->conversation($this->channelFor($merchant, 'whatsapp'));

        $this->actingAs($owner)->post('/scheduled-messages', [
            'conversation_id' => $conversation->id, 'body' => 'Hi', 'scheduled_at' => now()->addDays(2)->toISOString(),
        ])->assertSessionHasErrors('scheduled_at');

        $this->actingAs($owner)->post('/scheduled-messages', [
            'conversation_id' => $conversation->id, 'body' => 'Hi', 'scheduled_at' => now()->addHours(3)->toISOString(),
        ])->assertSessionHasNoErrors();
    }

    public function test_no_order_follow_up_is_sent_once_and_conversion_is_recorded(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');
        $quiet = $this->conversation($channel, ['last_inbound_at' => now()->subHours(3)]);
        $tooRecent = $this->conversation($channel, ['last_inbound_at' => now()->subMinutes(30)]);
        $tooOld = $this->conversation($channel, ['last_inbound_at' => now()->subDays(5)]);
        $sequence = FollowUpSequence::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'name' => 'Nudge', 'message_template' => 'Hi {customer_name}, still interested? {shop_name}',
            'delay_hours' => 2, 'trigger_condition' => 'no_order', 'is_active' => true,
        ]);

        $this->artisan('followups:run')->assertSuccessful();
        $this->artisan('followups:run')->assertSuccessful();

        $this->assertSame([$quiet->id], FollowUpLog::pluck('conversation_id')->all());
        $message = Message::where('conversation_id', $quiet->id)->where('direction', 'outbound')->sole();
        $this->assertSame("Hi Arta, still interested? {$merchant->business_name}", $message->body);
        $this->assertSame(1, $sequence->fresh()->sent_count);
        $this->assertSame(0, Message::whereIn('conversation_id', [$tooRecent->id, $tooOld->id])->count());

        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Cap', 'price' => 10, 'stock' => 5, 'is_active' => true]);
        app(OrderService::class)->create($merchant, [
            'customer_name' => 'Arta', 'customer_phone' => '+38344111222', 'shipping_city' => 'Prishtina', 'shipping_street' => 'A 1',
            'payment_method' => 'cod', 'conversation_id' => $quiet->id, 'items' => [['product_id' => $product->id, 'qty' => 1]],
        ], OrderSource::Inbox, $owner);

        $this->artisan('followups:run')->assertSuccessful();
        $this->assertSame('converted', FollowUpLog::sole()->status);
        $this->assertSame(1, $sequence->fresh()->converted_count);
    }

    public function test_follow_ups_skip_closed_windows_and_paused_sequences(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $channel = $this->channelFor($merchant, 'whatsapp');
        $this->conversation($channel, ['last_inbound_at' => now()->subHours(30)]);
        $this->conversation($channel, ['last_inbound_at' => now()->subHours(3)]);
        FollowUpSequence::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'name' => 'Late', 'message_template' => 'Hi', 'delay_hours' => 25,
            'trigger_condition' => 'no_order', 'is_active' => true,
        ]);
        FollowUpSequence::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'name' => 'Paused', 'message_template' => 'Hi', 'delay_hours' => 2,
            'trigger_condition' => 'no_order', 'is_active' => false,
        ]);

        $this->artisan('followups:run')->assertSuccessful();

        $this->assertSame(0, Message::count());
        $this->assertSame(0, FollowUpLog::count());
    }
}
