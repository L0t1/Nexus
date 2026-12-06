<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderForm;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class OrderFormTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function product(Merchant $merchant, array $attrs = []): Product
    {
        return Product::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $merchant->id, 'name' => 'Hoodie', 'price' => 40, 'stock' => 5, 'is_active' => true,
        ], $attrs));
    }

    private function form(Merchant $merchant, array $attrs = []): OrderForm
    {
        return OrderForm::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $merchant->id,
            'slug' => 'shop-'.Str::lower(Str::random(6)),
            'title' => 'Order here',
            'payment_methods' => ['cod'],
            'shipping_cost' => 3,
            'is_active' => true,
        ], $attrs));
    }

    private function submission(array $items, array $extra = []): array
    {
        return array_merge([
            'token' => (string) Str::uuid(),
            'customer_name' => 'Ana Krasniqi',
            'customer_phone' => '+383 44 111 222',
            'shipping_city' => 'Prishtina',
            'shipping_street' => 'Rruga B, 12',
            'payment_method' => 'cod',
            'items' => $items,
        ], $extra);
    }

    public function test_public_page_shows_only_sellable_products(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $this->product($merchant, ['name' => 'In stock']);
        $this->product($merchant, ['name' => 'Sold out', 'stock' => 0]);
        $this->product($merchant, ['name' => 'Hidden', 'is_active' => false]);

        $this->get("/f/{$form->slug}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('OrderForms/Public')
                ->has('products', 1)
                ->where('products.0.name', 'In stock')
                ->where('products.0.max', 5));
    }

    public function test_deleted_products_cannot_be_seen_or_ordered(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $this->product($merchant, ['name' => 'Still sold']);
        $deleted = $this->product($merchant, ['name' => 'Deleted']);
        $deleted->delete();

        $this->get("/f/{$form->slug}")
            ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Still sold'));
        $this->get("/shop/{$merchant->business_slug}")
            ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Still sold'));

        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $deleted->id, 'quantity' => 1]]))
            ->assertSessionHasErrors();
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    public function test_submission_creates_a_draft_with_catalogue_prices(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant, ['free_shipping_over' => 100]);
        $product = $this->product($merchant);

        $response = $this->post("/f/{$form->slug}", $this->submission([
            ['product_id' => $product->id, 'qty' => 2, 'price' => 0.01],
        ], ['unit_price' => 0.01, 'total' => 0.01]));

        $order = Order::withoutGlobalScopes()->where('order_form_id', $form->id)->sole();
        $response->assertRedirect();
        $this->assertStringContainsString("/f/{$form->slug}/thanks/{$order->order_number}", $response->headers->get('Location'));

        $this->assertSame('draft', $order->fulfillment_status);
        $this->assertSame('form', $order->source);
        $this->assertSame('80.00', $order->subtotal);
        $this->assertSame('3.00', $order->shipping_cost);
        $this->assertSame('83.00', $order->total);
        $this->assertSame(0, $product->fresh()->reserved, 'drafts do not reserve stock');
        $this->assertSame(1, $form->fresh()->submissions_count);

        $contact = Contact::withoutGlobalScopes()->find($order->contact_id);
        $this->assertSame('form', $contact->platform);
        $this->assertSame($merchant->id, $contact->merchant_id);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('OrderForms/Thanks')->where('order.total', 83));
    }

    public function test_free_shipping_threshold_applies(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant, ['free_shipping_over' => 50]);
        $product = $this->product($merchant);

        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 2]]));

        $order = Order::withoutGlobalScopes()->where('order_form_id', $form->id)->sole();
        $this->assertSame('0.00', $order->shipping_cost);
        $this->assertSame('80.00', $order->total);
    }

    public function test_the_same_token_makes_one_order(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant);
        $payload = $this->submission([['product_id' => $product->id, 'qty' => 1]]);

        $first = $this->post("/f/{$form->slug}", $payload);
        $second = $this->post("/f/{$form->slug}", $payload);

        $this->assertSame(1, Order::withoutGlobalScopes()->where('order_form_id', $form->id)->count());
        $this->assertSame(parse_url($first->headers->get('Location'), PHP_URL_PATH), parse_url($second->headers->get('Location'), PHP_URL_PATH));
        $this->assertSame(1, $form->fresh()->submissions_count);
    }

    public function test_honeypot_submissions_are_dropped(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant);

        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 1]], ['website' => 'http://spam.example']))
            ->assertRedirect("/f/{$form->slug}");

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    public function test_auto_confirm_reserves_stock(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant, ['auto_confirm' => true]);
        $product = $this->product($merchant);

        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 2]]))->assertRedirect();

        $order = Order::withoutGlobalScopes()->where('order_form_id', $form->id)->sole();
        $this->assertSame('confirmed', $order->fulfillment_status);
        $this->assertSame(2, $product->fresh()->reserved);
    }

    public function test_more_than_available_is_refused(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant, ['stock' => 2]);

        $this->from("/f/{$form->slug}")
            ->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 3]]))
            ->assertSessionHasErrors('items.0.qty');

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    public function test_products_of_another_merchant_or_off_the_form_are_refused(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        [, $other] = $this->merchantWithOwner();
        $onForm = $this->product($merchant);
        $offForm = $this->product($merchant, ['name' => 'Not on form']);
        $foreign = $this->product($other);
        $form = $this->form($merchant, ['product_ids' => [$onForm->id]]);

        foreach ([$offForm, $foreign] as $product) {
            $this->from("/f/{$form->slug}")
                ->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 1]]))
                ->assertSessionHasErrors('items.0.product_id');
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    public function test_variant_products_need_an_option_and_use_its_price(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant, ['stock' => 0]);
        $variant = ProductVariant::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'product_id' => $product->id, 'name' => 'XL', 'price' => 45, 'stock' => 3, 'is_active' => true,
        ]);
        $product->forceFill(['stock' => 3])->save();

        $this->from("/f/{$form->slug}")
            ->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 1]]))
            ->assertSessionHasErrors('items.0.variant_id');

        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 2]]))->assertRedirect();
        $order = Order::withoutGlobalScopes()->where('order_form_id', $form->id)->sole();
        $this->assertSame('90.00', $order->subtotal);
    }

    public function test_email_is_refused_unless_the_form_asks_for_it(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant);

        $this->from("/f/{$form->slug}")
            ->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 1]], ['email' => 'a@example.com']))
            ->assertSessionHasErrors('email');
    }

    public function test_paused_forms_and_inactive_merchants_are_not_found(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $paused = $this->form($merchant, ['is_active' => false]);
        $this->get("/f/{$paused->slug}")->assertNotFound();

        $live = $this->form($merchant);
        $merchant->forceFill(['is_active' => false])->save();
        $this->get("/f/{$live->slug}")->assertNotFound();
    }

    public function test_thanks_page_needs_a_valid_signature(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $form = $this->form($merchant);
        $product = $this->product($merchant);
        $this->post("/f/{$form->slug}", $this->submission([['product_id' => $product->id, 'qty' => 1]]));
        $order = Order::withoutGlobalScopes()->sole();

        $this->get("/f/{$form->slug}/thanks/{$order->order_number}")->assertForbidden();
    }

    public function test_merchant_can_create_and_only_manage_own_forms(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        [$otherOwner] = $this->merchantWithOwner();
        $product = $this->product($merchant);

        $this->actingAs($owner)->post('/order-forms', [
            'title' => 'Summer', 'slug' => 'summer-shop', 'all_products' => false, 'product_ids' => [$product->id],
            'payment_methods' => ['cod', 'bank_transfer'], 'shipping_cost' => 2.5, 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $form = OrderForm::withoutGlobalScopes()->where('merchant_id', $merchant->id)->sole();
        $this->assertSame('summer-shop', $form->slug);
        $this->assertSame([$product->id], $form->product_ids);

        $this->actingAs($otherOwner)->put("/order-forms/{$form->id}", [
            'title' => 'Hijack', 'payment_methods' => ['cod'], 'shipping_cost' => 0,
        ])->assertStatus(404);
        $this->actingAs($otherOwner)->delete("/order-forms/{$form->id}")->assertStatus(404);
        $this->assertSame('Summer', $form->fresh()->title);

        // A taken link gets a generated one instead of failing.
        $this->actingAs($otherOwner)->post('/order-forms', [
            'title' => 'Mine', 'slug' => 'summer-shop', 'payment_methods' => ['cod'], 'shipping_cost' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertNotSame('summer-shop', OrderForm::withoutGlobalScopes()->where('title', 'Mine')->value('slug'));
    }

    public function test_agents_can_view_but_not_change_forms(): void
    {
        [, $merchant] = $this->merchantWithOwner();
        $agent = $this->agentFor($merchant);

        $this->actingAs($agent)->get('/order-forms')->assertOk();
        $this->actingAs($agent)->post('/order-forms', ['title' => 'X', 'payment_methods' => ['cod'], 'shipping_cost' => 0])->assertForbidden();
    }
}
