<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\ReplyTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    public function test_a_merchant_cannot_open_another_merchants_records(): void
    {
        [$ownerA, $merchantA] = $this->merchantWithOwner();
        [, $merchantB] = $this->merchantWithOwner();

        $contact = Contact::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'name' => 'Secret', 'platform' => 'manual']);
        $conversation = Conversation::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'contact_id' => $contact->id, 'platform' => 'manual']);
        $order = Order::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'customer_name' => 'Secret', 'customer_phone' => '+38344000000']);

        $this->actingAs($ownerA);

        $this->get("/orders/{$order->id}")->assertNotFound();
        $this->get("/contacts/{$contact->id}")->assertNotFound();
        $this->get("/inbox/{$conversation->id}")->assertNotFound();
        $this->patch("/orders/{$order->id}/status", ['fulfillment_status' => 'cancelled'])->assertNotFound();
        $this->delete("/orders/{$order->id}")->assertNotFound();

        $this->assertNull(Order::withoutGlobalScopes()->find($order->id)->deleted_at);
    }

    public function test_global_scope_limits_queries_to_the_signed_in_merchant(): void
    {
        [$ownerA, $merchantA] = $this->merchantWithOwner();
        [, $merchantB] = $this->merchantWithOwner();

        Contact::withoutGlobalScopes()->create(['merchant_id' => $merchantA->id, 'name' => 'Mine', 'platform' => 'manual']);
        Contact::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'name' => 'Theirs', 'platform' => 'manual']);

        $this->actingAs($ownerA);

        $this->assertSame(['Mine'], Contact::pluck('name')->all());
    }

    public function test_agents_see_their_employers_records(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);

        $contact = Contact::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Customer', 'platform' => 'manual']);

        $this->actingAs($agent)->get("/contacts/{$contact->id}")->assertOk();
    }

    public function test_only_shop_admins_can_export_customer_data(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);

        foreach (['/export/orders', '/export/contacts', '/export/products'] as $url) {
            $this->actingAs($agent)->get($url)->assertForbidden();
            $this->actingAs($owner)->get($url)->assertOk();
        }
    }

    public function test_template_search_never_returns_another_merchants_templates(): void
    {
        [$ownerA, $merchantA] = $this->merchantWithOwner();
        [, $merchantB] = $this->merchantWithOwner();

        ReplyTemplate::withoutGlobalScopes()->create(['merchant_id' => $merchantA->id, 'shortcut' => '/hello', 'name' => 'Greeting', 'body' => 'Hi']);
        ReplyTemplate::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'shortcut' => '/price', 'name' => 'Greeting B', 'body' => 'Secret pricing']);

        $response = $this->actingAs($ownerA)->getJson('/templates/search?q=greeting')->assertOk();

        $this->assertSame(['/hello'], collect($response->json())->pluck('shortcut')->all());
    }

    public function test_orders_cannot_reference_another_merchants_contact(): void
    {
        [$ownerA] = $this->merchantWithOwner();
        [, $merchantB] = $this->merchantWithOwner();
        $foreign = Contact::withoutGlobalScopes()->create(['merchant_id' => $merchantB->id, 'name' => 'Theirs', 'platform' => 'manual']);

        $this->actingAs($ownerA)->post('/orders', [
            'contact_id' => $foreign->id,
            'customer_name' => 'X',
            'customer_phone' => '+38344111222',
            'shipping_city' => 'Prishtina',
            'shipping_street' => 'Main 1',
            'payment_method' => 'cod',
            'items' => [['name' => 'Hoodie', 'qty' => 1, 'price' => 10]],
        ])->assertSessionHasErrors('contact_id');
    }
}
