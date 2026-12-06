<?php

namespace Tests\Feature;

use App\Jobs\ProcessAiOrder;
use App\Models\AiRun;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\AiChatService;
use App\Services\AiExtractionService;
use App\Services\InventoryService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class AiRunsTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => 'sk-test', 'services.openai.extraction_model' => 'gpt-4.1-nano', 'services.openai.chat_model' => 'gpt-4.1-mini']);
    }

    private function inbound(Merchant $merchant, string $body): Message
    {
        $contact = Contact::withoutGlobalScopes()->firstOrCreate(['merchant_id' => $merchant->id, 'platform' => 'whatsapp', 'external_id' => '38344'], ['name' => 'Arta']);
        $conversation = Conversation::withoutGlobalScopes()->firstOrCreate(['merchant_id' => $merchant->id, 'contact_id' => $contact->id], ['platform' => 'whatsapp', 'last_inbound_at' => now()]);

        return Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direction' => 'inbound', 'type' => 'text', 'body' => $body, 'status' => 'received']);
    }

    private function openAi(array $content, int $in = 1000, int $out = 100): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => is_string($content[0] ?? null) ? $content[0] : json_encode($content)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out],
        ])]);
    }

    public function test_extraction_is_validated_recorded_and_costed(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $message = $this->inbound($merchant, 'Dua 2 hoodie, Arta 044 123 456, Prishtina rr. Agim Ramadani 5');
        $this->openAi([
            'customer_name' => 'Arta', 'phone_number' => '044 123 456', 'city' => 'Prishtina', 'neighborhood' => null,
            'street_address' => 'Rr. Agim Ramadani 5', 'product_intent' => 'hoodie', 'quantity' => 2, 'has_order_intent' => true,
        ], 2000, 100);

        app(AiExtractionService::class)->extractOrderData($message);

        $message->refresh();
        $this->assertSame('ai', $message->ai_extraction['source']);
        $this->assertSame(2, $message->ai_extraction['quantity']);

        $run = AiRun::sole();
        $this->assertSame(['extraction', 'succeeded', 'gpt-4.1-nano', AiExtractionService::PROMPT_VERSION], [$run->purpose, $run->status, $run->model, $run->prompt_version]);
        $this->assertSame(2000, $run->input_tokens);
        $this->assertSame('0.000240', $run->cost_usd); // 2000 × 0.10 + 100 × 0.40 per million
        $this->assertSame(1, $merchant->fresh()->ai_monthly_messages_count);

        Http::assertSent(fn ($r) => $r['response_format']['type'] === 'json_schema' && $r['response_format']['json_schema']['strict'] === true);
    }

    public function test_extraction_marks_what_is_missing_and_drafts_with_the_named_option(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Hoodie', 'price' => 30, 'stock' => 0, 'is_active' => true]);
        foreach (['Black / M', 'Black / L', 'White / M'] as $name) {
            ProductVariant::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'product_id' => $product->id, 'name' => $name, 'stock' => 5, 'is_active' => true]);
        }

        app(InventoryService::class)->syncProductTotals($product);

        $answer = fn (array $content) => Http::response(['choices' => [['message' => ['content' => json_encode($content)], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]]);
        Http::fakeSequence('api.openai.com/*')
            ->pushResponse($answer([
                'customer_name' => null, 'phone_number' => null, 'city' => 'Prizren', 'neighborhood' => null, 'street_address' => null,
                'product_intent' => 'hoodie', 'variant' => 'black', 'quantity' => null, 'delivery_notes' => null, 'has_order_intent' => true, 'confidence' => 0.4,
            ]))
            ->pushResponse($answer([
                'customer_name' => 'Arta', 'phone_number' => '044123456', 'city' => 'Prishtina', 'neighborhood' => null, 'street_address' => 'Rr. Agim Ramadani 5',
                'product_intent' => 'hoodie', 'variant' => 'M black', 'quantity' => 1, 'delivery_notes' => 'Call before delivery', 'has_order_intent' => true, 'confidence' => 1.7,
            ]));

        // Unsure and incomplete: marked, and no draft order.
        $partial = $this->inbound($merchant, 'a e keni hoodie te zeze?');
        app(AiExtractionService::class)->extractOrderData($partial);
        $extraction = $partial->fresh()->ai_extraction;
        $this->assertSame(['customer_name', 'phone_number', 'street_address'], $extraction['missing_fields']);
        $this->assertTrue($extraction['requires_confirmation']);
        (new ProcessAiOrder($partial->fresh(), $partial->conversation))->handle(app(OrderService::class));
        $this->assertSame(0, Order::withoutGlobalScopes()->count());

        // Complete: a draft with the option the customer named, never a confirmed order.
        $full = $this->inbound($merchant, 'Arta 044123456, Prishtina rr. Agim Ramadani 5, 1 hoodie e zeze M, me thirrni para');
        app(AiExtractionService::class)->extractOrderData($full);
        $extraction = $full->fresh()->ai_extraction;
        $this->assertSame([], $extraction['missing_fields']);
        $this->assertNull($extraction['confidence'], 'a confidence outside 0..1 is dropped');
        $this->assertTrue($extraction['requires_confirmation']);

        (new ProcessAiOrder($full->fresh(), $full->conversation))->handle(app(OrderService::class));
        $order = Order::withoutGlobalScopes()->sole();
        $this->assertSame('draft', $order->fulfillment_status);
        $this->assertSame('Call before delivery', $order->shipping_notes);
        $this->assertSame('Black / M', $order->orderItems()->sole()->variant_name);
        $this->assertSame([], $order->ai_confidence['missing_fields']);
        $this->assertSame(0, $product->fresh()->reserved, 'drafts hold no stock');
    }

    public function test_answers_that_break_the_schema_are_rejected_and_not_charged(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $message = $this->inbound($merchant, 'hello, 044 123 456');
        $this->openAi(['customer_name' => ['not', 'a', 'string'], 'has_order_intent' => 'maybe']);

        app(AiExtractionService::class)->extractOrderData($message);

        $this->assertSame('invalid', AiRun::sole()->status);
        $this->assertSame(0, $merchant->fresh()->ai_monthly_messages_count);
        $this->assertSame('rules', $message->fresh()->ai_extraction['source'], 'falls back to pattern matching');
    }

    public function test_impossible_values_are_dropped(): void
    {
        $data = app(AiExtractionService::class)->validated(json_encode([
            'customer_name' => '  ', 'phone_number' => '12', 'city' => 'Prizren', 'neighborhood' => null,
            'street_address' => null, 'product_intent' => 'cap', 'quantity' => 5000, 'has_order_intent' => true,
        ]));

        $this->assertNull($data['customer_name']);
        $this->assertNull($data['phone_number']);
        $this->assertNull($data['quantity']);
        $this->assertSame('Prizren', $data['city']);
    }

    public function test_provider_errors_are_recorded_as_failed_runs(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $message = $this->inbound($merchant, 'Dua nje kapele');
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Rate limit reached']], 429)]);

        $this->assertNull(app(AiChatService::class)->generateReply($message, $message->conversation));

        $run = AiRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Rate limit', $run->error);
    }

    public function test_agents_get_a_draft_and_nothing_is_sent(): void
    {
        // Pro sells "AI reply suggestions", so drafts work from Pro upwards.
        [$owner, $merchant] = $this->merchantWithOwner('pro');
        $message = $this->inbound($merchant, 'A e keni kapelen ne te zeze?');
        $this->openAi(['Po, e kemi. Cmimi eshte 12 EUR.'], 800, 20);

        $this->actingAs($owner)->postJson("/inbox/{$message->conversation_id}/suggest-reply")
            ->assertOk()->assertJson(['draft' => 'Po, e kemi. Cmimi eshte 12 EUR.']);

        $this->assertSame(0, Message::where('direction', 'outbound')->count());
        $this->assertSame('suggestion', AiRun::sole()->purpose);
        $this->assertSame(1, $merchant->fresh()->ai_monthly_messages_count);
    }

    public function test_drafts_need_the_ai_plan_and_the_shop_own_conversation(): void
    {
        [$starter, $starterShop] = $this->merchantWithOwner('starter');
        $starterMessage = $this->inbound($starterShop, 'Hello');
        $this->actingAs($starter)->postJson("/inbox/{$starterMessage->conversation_id}/suggest-reply")->assertStatus(403);

        [, $merchant] = $this->merchantWithOwner('ultimate');
        $message = $this->inbound($merchant, 'Hello');
        [$otherUltimate] = $this->merchantWithOwner('ultimate');
        $this->actingAs($otherUltimate)->postJson("/inbox/{$message->conversation_id}/suggest-reply")->assertNotFound();
        $this->assertSame(0, AiRun::count());
    }

    public function test_cut_off_replies_are_not_sent(): void
    {
        [, $merchant] = $this->merchantWithOwner('ultimate');
        $message = $this->inbound($merchant, 'Tell me everything');
        $this->openAi([str_repeat('word ', 400)], 500, 400);

        $this->assertNull(app(AiChatService::class)->generateReply($message, $message->conversation));
        $this->assertSame('invalid', AiRun::sole()->status);
    }

    public function test_ai_settings_follow_the_plan(): void
    {
        [$starter] = $this->merchantWithOwner('starter');
        $this->actingAs($starter)->get('/settings/ai')->assertRedirect();

        // Pro pays for order detection: it sees usage and can switch detection off, but not auto-reply.
        [$pro, $proShop] = $this->merchantWithOwner('pro');
        $this->actingAs($pro)->get('/settings/ai')->assertOk();
        $this->actingAs($pro)->post('/settings/ai/extraction')->assertRedirect();
        $this->assertFalse($proShop->fresh()->ai_extraction_enabled);
        $this->assertFalse($proShop->fresh()->canRunAiExtraction());
        $this->actingAs($pro)->post('/settings/ai/extraction');
        $this->assertTrue($proShop->fresh()->ai_extraction_enabled);
        $this->actingAs($pro)->post('/settings/ai/toggle')->assertRedirect();
        $this->assertFalse((bool) $proShop->fresh()->ai_enabled);

        [$ultimate, $ultimateShop] = $this->merchantWithOwner('ultimate');
        $this->actingAs($ultimate)->post('/settings/ai/toggle')->assertRedirect();
        $this->assertTrue((bool) $ultimateShop->fresh()->ai_enabled);
    }
}
