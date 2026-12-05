<?php

namespace Tests\Feature;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Exceptions\OrderException;
use App\Models\Coupon;
use App\Models\Courier;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class OrderLifecycleTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function product(Merchant $merchant, array $attrs = []): Product
    {
        return Product::withoutGlobalScopes()->create(array_merge([
            'merchant_id' => $merchant->id, 'name' => 'Hoodie', 'price' => 40, 'stock' => 5, 'is_active' => true,
        ], $attrs));
    }

    private function orderInput(array $items, array $extra = []): array
    {
        return array_merge([
            'customer_name' => 'Ana',
            'customer_phone' => '+38344111222',
            'shipping_city' => 'Prishtina',
            'shipping_street' => 'Main 1',
            'payment_method' => 'cod',
            'items' => $items,
        ], $extra);
    }

    public function test_confirming_reserves_stock_and_shipping_deducts_it(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $service = app(OrderService::class);

        $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 2]]), OrderSource::Manual, $owner);

        $this->assertSame('confirmed', $order->fulfillment_status);
        $product->refresh();
        $this->assertSame(5, $product->stock);
        $this->assertSame(2, $product->reserved);
        $this->assertSame(3, $product->available);

        $service->dispatch($order, null, 'TRK1', $owner);
        $product->refresh();
        $this->assertSame(3, $product->stock);
        $this->assertSame(0, $product->reserved);

        $service->transition($order->fresh(), OrderStatus::Delivered, $owner);
        $order->refresh();
        $this->assertSame('collected', $order->payment_status);
        $this->assertNotNull($order->paid_at);

        $service->transition($order, OrderStatus::Returned, $owner, ['restock' => true]);
        $this->assertSame(5, $product->fresh()->stock);

        $this->assertSame(['reserve', 'sale', 'return'], StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->orderBy('id')->pluck('type')->all());
    }

    public function test_cancelling_releases_reserved_stock(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $service = app(OrderService::class);

        $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 3]]), OrderSource::Manual, $owner);
        $this->assertSame(3, $product->fresh()->reserved);

        $service->transition($order, OrderStatus::Cancelled, $owner);
        $product->refresh();
        $this->assertSame(0, $product->reserved);
        $this->assertSame(5, $product->stock);
        $this->assertSame('returned', $order->fresh()->payment_status);
    }

    public function test_cannot_oversell(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant, ['stock' => 2]);
        $service = app(OrderService::class);

        $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 2]]), OrderSource::Manual, $owner);

        try {
            $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);
            $this->fail('Expected an out of stock error.');
        } catch (OrderException $e) {
            $this->assertStringContainsString('out of stock', $e->getMessage());
        }

        // The failed order was rolled back completely.
        $this->assertSame(1, Order::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $this->assertSame(2, $product->fresh()->reserved);
    }

    public function test_invalid_transitions_are_refused(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $service = app(OrderService::class);
        $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);

        $this->actingAs($owner)->patch("/orders/{$order->id}/status", ['fulfillment_status' => 'delivered'])
            ->assertSessionHasErrors('fulfillment_status');
        $this->assertSame('confirmed', $order->fresh()->fulfillment_status);

        $service->transition($order, OrderStatus::Cancelled, $owner);
        $this->expectException(OrderException::class);
        $service->transition($order->fresh(), OrderStatus::Confirmed, $owner);
    }

    public function test_variants_track_their_own_stock(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();

        $this->actingAs($owner)->post('/products', [
            'name' => 'T-shirt',
            'price' => 20,
            'variants' => [
                ['name' => 'S', 'stock' => 2],
                ['name' => 'M', 'stock' => 4, 'price' => 22],
            ],
        ])->assertSessionHasNoErrors();

        $product = Product::withoutGlobalScopes()->where('merchant_id', $merchant->id)->firstOrFail();
        $this->assertSame(6, $product->stock);
        $m = ProductVariant::withoutGlobalScopes()->where('name', 'M')->firstOrFail();

        $service = app(OrderService::class);

        // A product with variants needs a variant chosen before confirming.
        try {
            $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);
            $this->fail('Expected a variant error.');
        } catch (OrderException $e) {
            $this->assertStringContainsString('variant', $e->getMessage());
        }

        $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'variant_id' => $m->id, 'qty' => 3]]), OrderSource::Manual, $owner);
        $this->assertSame('66.00', $order->subtotal);
        $this->assertSame(3, $m->fresh()->reserved);
        $this->assertSame(3, $product->fresh()->reserved);
        $this->assertSame('T-shirt (M)', $order->items[0]['name']);
    }

    public function test_public_prices_come_from_the_catalogue(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);

        $order = app(OrderService::class)->create($merchant,
            $this->orderInput([['product_id' => $product->id, 'qty' => 1, 'price' => 0.01]]), OrderSource::Form, null, trustPrices: false);
        $this->assertSame('40.00', $order->total);

        $this->expectException(OrderException::class);
        app(OrderService::class)->create($merchant,
            $this->orderInput([['name' => 'Anything', 'qty' => 1, 'price' => 1]]), OrderSource::Form, null, trustPrices: false);
    }

    public function test_coupon_is_applied_and_released_on_cancel(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $coupon = Coupon::withoutGlobalScopes()->create([
            'merchant_id' => $merchant->id, 'code' => 'SAVE10', 'name' => 'Ten', 'type' => 'percentage', 'value' => 10, 'is_active' => true,
        ]);
        $service = app(OrderService::class);

        $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 2]], ['coupon_code' => 'save10', 'shipping_cost' => 3]), OrderSource::Manual, $owner);
        $this->assertSame('8.00', $order->discount_amount);
        $this->assertSame('75.00', $order->total);
        $this->assertSame(1, $coupon->fresh()->usage_count);

        $service->transition($order, OrderStatus::Cancelled, $owner);
        $this->assertSame(0, $coupon->fresh()->usage_count);
    }

    public function test_drafts_do_not_use_quota_or_stock_until_confirmed(): void
    {
        config(['plans.tiers.starter.limits.orders_per_month' => 1]);
        [$owner, $merchant] = $this->merchantWithOwner('starter');
        $product = $this->product($merchant);
        $service = app(OrderService::class);

        $draft = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Ai, null, confirm: false);
        $this->assertSame('draft', $draft->fulfillment_status);
        $this->assertSame(0, $product->fresh()->reserved);
        $this->assertSame(0, $merchant->entitlements()->ordersThisMonth());

        $service->transition($draft, OrderStatus::Confirmed, $owner);
        $this->assertSame(1, $merchant->entitlements()->ordersThisMonth());

        $this->expectException(OrderException::class);
        $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);
    }

    public function test_idempotency_key_returns_the_same_order(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $service = app(OrderService::class);
        $input = $this->orderInput([['product_id' => $product->id, 'qty' => 1]], ['idempotency_key' => 'abc']);

        $a = $service->create($merchant, $input, OrderSource::Form, null, trustPrices: false);
        $b = $service->create($merchant, $input, OrderSource::Form, null, trustPrices: false);

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, $product->fresh()->reserved);
    }

    public function test_cod_settlement_reconciles_courier_cash(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $courier = Courier::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Fast', 'fee_per_parcel' => 2]);
        $service = app(OrderService::class);

        $ids = [];
        foreach ([1, 2] as $qty) {
            $order = $service->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => $qty]]), OrderSource::Manual, $owner);
            $service->dispatch($order, $courier, null, $owner);
            $service->transition($order->fresh(), OrderStatus::Delivered, $owner);
            $ids[] = $order->id;
        }

        $this->actingAs($owner)->get('/delivery')->assertOk();

        // Orders total 40 + 80 = 120, fees 2 x 2 = 4, courier pays 115: 1 short.
        $this->actingAs($owner)->post('/settlements', [
            'courier_id' => $courier->id,
            'order_ids' => $ids,
            'received_amount' => 115,
            'settled_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $settlement = $courier->settlements()->firstOrFail();
        $this->assertSame('120.00', $settlement->expected_amount);
        $this->assertSame('4.00', $settlement->fees_amount);
        $this->assertSame('-1.00', $settlement->difference);
        $this->assertSame(0, Order::withoutGlobalScopes()->codPending()->count());

        // The same orders cannot be settled twice.
        $this->actingAs($owner)->post('/settlements', [
            'courier_id' => $courier->id, 'order_ids' => $ids, 'received_amount' => 115, 'settled_on' => now()->toDateString(),
        ])->assertSessionHasErrors('order_ids');
    }

    public function test_other_merchants_courier_cannot_be_used(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        [, $other] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $foreign = Courier::withoutGlobalScopes()->create(['merchant_id' => $other->id, 'name' => 'Theirs']);
        $order = app(OrderService::class)->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);

        $this->actingAs($owner)->post("/orders/{$order->id}/dispatch", ['courier_id' => $foreign->id])
            ->assertSessionHasErrors('courier_id');
        $this->assertSame('confirmed', $order->fresh()->fulfillment_status);
    }

    public function test_order_and_product_pages_load(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $order = app(OrderService::class)->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);
        $draft = app(OrderService::class)->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Ai, null, confirm: false);

        $this->actingAs($owner)->get('/orders')->assertOk();
        $this->actingAs($owner)->get("/orders/{$order->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Orders/Show')->where('transitions', ['dispatched', 'cancelled']));
        $this->actingAs($owner)->get("/orders/{$draft->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('catalog', 1));
        $this->actingAs($owner)->get('/products')->assertOk();
        $this->actingAs($owner)->getJson("/products/{$product->id}/movements")->assertOk()->assertJsonCount(1, 'movements');
    }

    public function test_editing_and_confirming_a_draft(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $draft = app(OrderService::class)->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Ai, null, confirm: false);

        $this->actingAs($owner)->put("/orders/{$draft->id}", $this->orderInput([['product_id' => $product->id, 'qty' => 3]], ['confirm' => true]))
            ->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame('confirmed', $draft->fulfillment_status);
        $this->assertSame('120.00', $draft->subtotal);
        $this->assertSame(3, $product->fresh()->reserved);
    }

    public function test_stock_adjustment_is_recorded(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);

        $this->actingAs($owner)->post("/products/{$product->id}/stock", ['type' => 'restock', 'quantity' => 10, 'note' => 'Delivery from supplier'])
            ->assertSessionHasNoErrors();
        $this->assertSame(15, $product->fresh()->stock);

        $this->actingAs($owner)->put("/products/{$product->id}", ['name' => 'Hoodie', 'price' => 40, 'stock' => 12])
            ->assertSessionHasNoErrors();
        $this->assertSame(12, $product->fresh()->stock);
        $this->assertSame([10, -3], StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->orderBy('id')->pluck('stock_change')->all());
    }

    public function test_confirmed_orders_cannot_be_deleted(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner();
        $product = $this->product($merchant);
        $order = app(OrderService::class)->create($merchant, $this->orderInput([['product_id' => $product->id, 'qty' => 1]]), OrderSource::Manual, $owner);

        $this->actingAs($owner)->delete("/orders/{$order->id}")->assertSessionHasErrors('order');
        $this->assertNotSoftDeleted($order);
    }
}
