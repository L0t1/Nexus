<?php

namespace Tests\Feature;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SalesMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesMerchants;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use CreatesMerchants, RefreshDatabase;

    private function order(Merchant $merchant, User $owner, Product $product, int $qty, bool $confirm = true): Order
    {
        return app(OrderService::class)->create($merchant, [
            'customer_name' => 'Ana', 'customer_phone' => '+38344111222', 'shipping_city' => 'Prishtina', 'shipping_street' => 'A 1',
            'payment_method' => 'cod', 'items' => [['product_id' => $product->id, 'qty' => $qty]],
        ], OrderSource::Manual, $owner, confirm: $confirm);
    }

    public function test_revenue_counts_only_confirmed_orders_that_were_not_cancelled(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner('pro');
        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Cap', 'price' => 10, 'stock' => 100, 'is_active' => true]);

        $this->order($merchant, $owner, $product, 2);                 // 20, counts
        $this->order($merchant, $owner, $product, 5, confirm: false); // draft, does not
        $cancelled = $this->order($merchant, $owner, $product, 3);
        app(OrderService::class)->transition($cancelled, OrderStatus::Cancelled, $owner);

        $this->actingAs($owner)->get('/analytics?days=7')->assertInertia(fn ($page) => $page
            ->where('summary.total_revenue', 20)
            ->where('summary.total_orders', 1)
            ->where('summary.avg_order_value', 20)
            ->where('summary.cancelled_orders', 1)
            ->where('topProducts.0.name', 'Cap')
            ->where('topProducts.0.sold', 2));

        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn ($page) => $page->where('stats.revenue_today', 20)->where('stats.orders_today', 1));
    }

    public function test_days_follow_the_merchants_time_zone(): void
    {
        // 23:30 UTC on 5 Dec is already 6 Dec in Tokyo (UTC+9).
        Carbon::setTestNow(Carbon::parse('2026-12-06 02:00:00', 'UTC'));
        [$owner, $merchant] = $this->merchantWithOwner('pro', ['timezone' => 'Asia/Tokyo']);
        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Cap', 'price' => 10, 'stock' => 100, 'is_active' => true]);

        $order = $this->order($merchant, $owner, $product, 1);
        $order->forceFill(['confirmed_at' => Carbon::parse('2026-12-05 23:30:00', 'UTC')])->save();
        $old = $this->order($merchant, $owner, $product, 1);
        $old->forceFill(['confirmed_at' => Carbon::parse('2026-12-05 14:00:00', 'UTC')])->save(); // 5 Dec 23:00 Tokyo

        $metrics = new SalesMetrics($merchant);
        $this->assertSame(['orders' => 1, 'revenue' => 10.0], $metrics->totals($metrics->now()->startOfDay()));

        $days = collect($metrics->daily(2))->keyBy('date');
        $this->assertSame(1, $days['2026-12-06']['orders']);
        $this->assertSame(1, $days['2026-12-05']['orders']);

        Carbon::setTestNow();
    }

    public function test_order_numbers_carry_the_shops_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 20:00:00', 'UTC')); // already 11 March in Tokyo
        [$owner, $merchant] = $this->merchantWithOwner('pro', ['timezone' => 'Asia/Tokyo']);
        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Cap', 'price' => 10, 'stock' => 100, 'is_active' => true]);

        $this->assertStringStartsWith('NX-20260311-', $this->order($merchant, $owner, $product, 1)->order_number);

        Carbon::setTestNow();
    }

    public function test_return_rate_is_returned_over_finished_orders(): void
    {
        [$owner, $merchant] = $this->merchantWithOwner('pro');
        $product = Product::withoutGlobalScopes()->create(['merchant_id' => $merchant->id, 'name' => 'Cap', 'price' => 10, 'stock' => 100, 'is_active' => true]);
        $service = app(OrderService::class);

        foreach ([OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Returned] as $end) {
            $order = $this->order($merchant, $owner, $product, 1);
            $service->dispatch($order, null, null, $owner);
            $service->transition($order->fresh(), OrderStatus::Delivered, $owner);
            if ($end === OrderStatus::Returned) {
                $service->transition($order->fresh(), OrderStatus::Returned, $owner);
            }
        }
        $this->order($merchant, $owner, $product, 1); // still open: not part of the rate

        $this->actingAs($owner)->get('/analytics')->assertInertia(fn ($page) => $page
            ->where('summary.delivered_orders', 3)
            ->where('summary.returned_orders', 1)
            ->where('summary.return_rate', 25)
            ->where('summary.delivery_rate', 75));
    }
}
