<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StockState;
use App\Exceptions\OrderException;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Courier;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The only place orders are created or change status.
 *
 * - Prices: lines that point at a product are priced from the catalogue.
 *   Staff may override a price ($trustPrices); public order forms never can.
 * - Stock: confirming reserves, shipping deducts, cancelling releases,
 *   returning restocks (see InventoryService). All inside one transaction.
 * - Status changes follow OrderStatus::allowedTransitions().
 * - Plan limits: confirming an order uses one order from the monthly quota.
 * - Side effects (customer notification, activity log) run after commit.
 */
class OrderService
{
    public function __construct(
        private InventoryService $inventory,
        private NotificationService $notifications,
    ) {}

    /**
     * @param  array{
     *     customer_name: string, customer_phone?: ?string, shipping_city?: ?string,
     *     shipping_neighborhood?: ?string, shipping_street?: ?string, shipping_notes?: ?string,
     *     items?: list<array{product_id?: ?int, variant_id?: ?int, name?: ?string, qty: int, price?: numeric|null}>,
     *     shipping_cost?: numeric|null, payment_method?: ?string, contact_id?: ?int,
     *     conversation_id?: ?int, internal_notes?: ?string, coupon_code?: ?string,
     *     idempotency_key?: ?string, ai_confidence?: ?array, order_form_id?: ?int, free_shipping_over?: numeric|null
     * }  $input
     */
    public function create(Merchant $merchant, array $input, OrderSource $source, ?User $user = null, bool $confirm = true, bool $trustPrices = false): Order
    {
        if (! empty($input['idempotency_key'])) {
            $existing = Order::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('merchant_id', $merchant->id)
                ->where('idempotency_key', $input['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }

        try {
            $order = DB::transaction(function () use ($merchant, $input, $source, $user, $confirm, $trustPrices) {
                $lines = $this->priceLines($merchant, $input['items'] ?? [], $trustPrices);

                $order = new Order;
                $order->forceFill([
                    'merchant_id' => $merchant->id,
                    'contact_id' => $input['contact_id'] ?? null,
                    'conversation_id' => $input['conversation_id'] ?? null,
                    'created_by' => $user?->id,
                    'source' => $source->value,
                    'order_form_id' => $input['order_form_id'] ?? null,
                    'idempotency_key' => $input['idempotency_key'] ?? null,
                    'customer_name' => $input['customer_name'],
                    'customer_phone' => $input['customer_phone'] ?? '',
                    'shipping_city' => $input['shipping_city'] ?? null,
                    'shipping_neighborhood' => $input['shipping_neighborhood'] ?? null,
                    'shipping_street' => $input['shipping_street'] ?? null,
                    'shipping_notes' => $input['shipping_notes'] ?? null,
                    'shipping_cost' => round((float) ($input['shipping_cost'] ?? 0), 2),
                    'payment_method' => $input['payment_method'] ?? 'cod',
                    'payment_status' => PaymentStatus::Pending->value,
                    'currency' => $merchant->currency(),
                    'tax_rate' => (float) ($merchant->default_tax_rate ?? 0),
                    'fulfillment_status' => OrderStatus::Draft->value,
                    'stock_state' => StockState::None->value,
                    'is_ai_generated' => $source === OrderSource::Ai,
                    'ai_confidence' => $input['ai_confidence'] ?? null,
                    'internal_notes' => $input['internal_notes'] ?? null,
                ]);
                $order->save();

                $this->writeLines($order, $lines);
                if (isset($input['free_shipping_over']) && array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_price'], $lines)) >= (float) $input['free_shipping_over']) {
                    $order->shipping_cost = 0;
                }
                $this->applyCoupon($order, $input['coupon_code'] ?? null, $merchant);
                $this->recalculate($order, $merchant);
                $order->save();

                OrderEvent::log($order, 'created', match ($source) {
                    OrderSource::Ai => 'Draft order suggested by AI from the conversation.',
                    OrderSource::Form => 'Order submitted by the customer on an order form.',
                    default => 'Order created by '.($user->name ?? 'the system').'.',
                }, ['source' => $source->value], $user?->id, $user === null);

                if ($confirm) {
                    $this->doConfirm($order, $merchant, $user);
                    OrderEvent::log($order, 'status_change', 'Order confirmed.', ['from' => 'draft', 'to' => 'confirmed'], $user?->id, $user === null);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Same idempotency key submitted twice at the same moment.
            if (! empty($input['idempotency_key'])) {
                return Order::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('merchant_id', $merchant->id)
                    ->where('idempotency_key', $input['idempotency_key'])->firstOrFail();
            }
            throw $e;
        }

        ActivityLog::record($merchant->id, 'order.created', "Created order #{$order->order_number} for {$order->customer_name}.", 'Order', $order->id, [
            'order' => $order->order_number,
            'customer' => $order->customer_name,
            'source' => $source->value,
        ]);

        if ($order->status() === OrderStatus::Confirmed) {
            $this->notify($order, OrderStatus::Confirmed);
        }

        return $order->fresh(['orderItems']);
    }

    /**
     * Change the customer details, lines, shipping or coupon of an order that
     * has not been confirmed yet.
     */
    public function updateDraft(Order $order, array $input, ?User $user = null, bool $trustPrices = true): Order
    {
        if ($order->status() !== OrderStatus::Draft) {
            throw new OrderException('Only draft orders can be edited. Cancel and re-create a confirmed order instead.');
        }

        $merchant = $order->merchant;

        DB::transaction(function () use ($order, $input, $user, $trustPrices, $merchant) {
            $order->fill(array_intersect_key($input, array_flip([
                'customer_name', 'customer_phone', 'shipping_city', 'shipping_neighborhood',
                'shipping_street', 'shipping_notes', 'payment_method', 'internal_notes', 'contact_id',
            ])));
            if (array_key_exists('shipping_cost', $input)) {
                $order->shipping_cost = round((float) $input['shipping_cost'], 2);
            }

            if (array_key_exists('items', $input)) {
                $lines = $this->priceLines($merchant, $input['items'], $trustPrices);
                $order->orderItems()->delete();
                $this->writeLines($order, $lines);
            }

            if (array_key_exists('coupon_code', $input)) {
                $this->removeCoupon($order);
                $this->applyCoupon($order, $input['coupon_code'], $merchant);
            }

            $this->recalculate($order, $merchant);
            $order->save();

            OrderEvent::log($order, 'edited', 'Draft order edited by '.($user->name ?? 'the system').'.', [], $user?->id, $user === null);
        });

        return $order->fresh(['orderItems']);
    }

    /**
     * Move an order to a new status.
     *
     * @param  array{restock?: bool, reason?: ?string}  $options
     */
    public function transition(Order $order, OrderStatus $to, ?User $user = null, array $options = []): Order
    {
        $from = $order->status();

        DB::transaction(function () use ($order, $to, $user, $options, &$from) {
            $order->refresh();
            $order = Order::withoutGlobalScope(MerchantScope::class)->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status();

            if (! $from->canTransitionTo($to)) {
                throw new OrderException("An order that is {$this->label($from)} cannot be marked {$this->label($to)}.", 'fulfillment_status');
            }

            $merchant = $order->merchant;

            match (true) {
                $to === OrderStatus::Confirmed => $this->doConfirm($order, $merchant, $user),
                $to === OrderStatus::Cancelled => $this->doCancel($order, $user, $options['reason'] ?? null),
                $to === OrderStatus::Returned => $this->doReturn($order, $user, $options['restock'] ?? true, $options['reason'] ?? null),
                $to->isShipped() => $this->doShip($order, $to, $user),
                default => throw new \LogicException("No handler for moving an order to {$to->value}."),
            };

            OrderEvent::log($order, 'status_change', "Status changed from {$this->label($from)} to {$this->label($to)}.", [
                'from' => $from->value,
                'to' => $to->value,
            ], $user?->id, $user === null);
        });

        $order->refresh();

        ActivityLog::record($order->merchant_id, 'order.status_changed', "Updated order #{$order->order_number} status to {$to->value}.", 'Order', $order->id, [
            'order' => $order->order_number,
            'status' => $to->value,
        ]);

        $this->notify($order, $to);

        return $order;
    }

    /** Hand an order to a courier. Tracking number and courier are entered by the merchant. */
    public function dispatch(Order $order, ?Courier $courier, ?string $trackingNumber, ?User $user = null, ?float $courierFee = null): Order
    {
        if ($courier && $courier->merchant_id !== $order->merchant_id) {
            throw new OrderException('That courier does not belong to this business.', 'courier_id');
        }

        $order->forceFill([
            'courier_id' => $courier?->id,
            'courier_provider' => $courier?->name,
            'tracking_number' => $trackingNumber ?: null,
            'courier_fee' => $courierFee ?? $courier?->fee_per_parcel,
        ])->save();

        return $this->transition($order, OrderStatus::Dispatched, $user);
    }

    public function setPaymentStatus(Order $order, PaymentStatus $status, ?User $user = null): Order
    {
        if ($order->payment_status === $status->value) {
            return $order;
        }
        // Money the courier already paid over cannot become unpaid; it can only be refunded.
        if ($order->courier_settlement_id && ! in_array($status, [PaymentStatus::Collected, PaymentStatus::Refunded], true)) {
            throw new OrderException('This order is part of a courier settlement. Its payment can only be marked refunded.', 'payment_status');
        }

        $order->forceFill([
            'payment_status' => $status->value,
            'paid_at' => $status === PaymentStatus::Collected ? ($order->paid_at ?? now()) : $order->paid_at,
        ])->save();

        OrderEvent::log($order, 'payment_change', "Payment status changed to {$status->value}.", ['to' => $status->value], $user?->id);

        return $order;
    }

    // ─── Status effects (run inside the transaction) ──────────────────────

    private function doConfirm(Order $order, Merchant $merchant, ?User $user): void
    {
        if (! $merchant->entitlements()->canCreateOrder()) {
            $limit = $merchant->entitlements()->limit('orders_per_month');
            throw new OrderException("You have reached your plan limit of {$limit} orders this month.", 'limit');
        }

        if ($order->orderItems()->count() === 0) {
            throw new OrderException('Add at least one item before confirming.', 'items');
        }

        $this->inventory->reserve($order, $user);

        $order->forceFill([
            'fulfillment_status' => OrderStatus::Confirmed->value,
            'stock_state' => StockState::Reserved->value,
            'confirmed_at' => now(),
        ])->save();

        $this->contactFor($order)?->incrementOrderStats((float) $order->total);
    }

    private function doShip(Order $order, OrderStatus $to, ?User $user): void
    {
        if (in_array($order->stockState(), [StockState::None, StockState::Reserved], true)) {
            $this->inventory->consume($order, $user);
            $order->stock_state = StockState::Consumed->value;
        }

        $updates = ['fulfillment_status' => $to->value];
        if (! $order->dispatched_at) {
            $updates['dispatched_at'] = now();
        }
        if ($to === OrderStatus::Delivered) {
            $updates['delivered_at'] = now();
            // The customer paid on delivery; the courier now holds the cash.
            if ($order->payment_method === 'cod' && $order->payment_status === PaymentStatus::Pending->value) {
                $updates['payment_status'] = PaymentStatus::Collected->value;
                $updates['paid_at'] = now();
            }
        }

        $order->forceFill($updates)->save();
    }

    private function doCancel(Order $order, ?User $user, ?string $reason): void
    {
        $wasCounted = $order->status() !== OrderStatus::Draft;
        $this->inventory->release($order, $user);

        $order->forceFill([
            'fulfillment_status' => OrderStatus::Cancelled->value,
            'stock_state' => StockState::Released->value,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
            'payment_status' => $order->payment_status === PaymentStatus::Pending->value ? PaymentStatus::Returned->value : $order->payment_status,
        ])->save();

        $this->releaseCoupon($order);
        if ($wasCounted) {
            $this->decrementContactStats($order);
        }
    }

    private function doReturn(Order $order, ?User $user, bool $restock, ?string $reason): void
    {
        if ($restock) {
            $this->inventory->restock($order, $user);
        }

        $order->forceFill([
            'fulfillment_status' => OrderStatus::Returned->value,
            'stock_state' => StockState::Released->value,
            'returned_at' => now(),
            'cancel_reason' => $reason ?? $order->cancel_reason,
            'payment_status' => $order->payment_status === PaymentStatus::Pending->value ? PaymentStatus::Returned->value : $order->payment_status,
        ])->save();

        $this->decrementContactStats($order);
    }

    // ─── Pricing ──────────────────────────────────────────────────────────

    /**
     * @return list<array{product_id: ?int, product_variant_id: ?int, name: string, variant_name: ?string, sku: ?string, quantity: int, unit_price: float}>
     */
    private function priceLines(Merchant $merchant, array $items, bool $trustPrices): array
    {
        if ($items === []) {
            throw new OrderException('Add at least one item.', 'items');
        }

        $productIds = collect($items)->pluck('product_id')->filter()->unique();
        $products = Product::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->whereIn('id', $productIds)->get()->keyBy('id');
        $variantIds = collect($items)->pluck('variant_id')->filter()->unique();
        $variants = ProductVariant::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->whereIn('id', $variantIds)->get()->keyBy('id');

        $lines = [];
        foreach (array_values($items) as $i => $item) {
            $qty = (int) ($item['qty'] ?? $item['quantity'] ?? 0);
            if ($qty < 1 || $qty > 10000) {
                throw new OrderException('Each quantity must be between 1 and 10,000.', "items.{$i}.qty");
            }

            $productId = $item['product_id'] ?? null;
            if ($productId) {
                $product = $products->get($productId);
                if (! $product) {
                    throw new OrderException('One of the products is no longer available.', "items.{$i}.product_id");
                }
                if (! $trustPrices && ! $product->is_active) {
                    throw new OrderException("\"{$product->name}\" is not available.", "items.{$i}.product_id");
                }

                $variant = null;
                if (! empty($item['variant_id'])) {
                    $variant = $variants->get($item['variant_id']);
                    if (! $variant || $variant->product_id !== $product->id || (! $trustPrices && ! $variant->is_active)) {
                        throw new OrderException("That option of \"{$product->name}\" is not available.", "items.{$i}.variant_id");
                    }
                }

                $catalogPrice = (float) ($variant->price ?? $product->price);
                $price = $trustPrices && isset($item['price']) && $item['price'] !== '' ? (float) $item['price'] : $catalogPrice;

                $lines[] = [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'name' => $product->name,
                    'variant_name' => $variant?->name,
                    'sku' => $variant?->sku ?: $product->sku,
                    'quantity' => $qty,
                    'unit_price' => round(max(0, $price), 2),
                ];

                continue;
            }

            // A free-text line (not in the catalogue): staff only.
            if (! $trustPrices) {
                throw new OrderException('Choose a product from the list.', "items.{$i}.product_id");
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                throw new OrderException('Each item needs a name.', "items.{$i}.name");
            }

            $lines[] = [
                'product_id' => null,
                'product_variant_id' => null,
                'name' => mb_substr($name, 0, 255),
                'variant_name' => null,
                'sku' => null,
                'quantity' => $qty,
                'unit_price' => round(max(0, (float) ($item['price'] ?? 0)), 2),
            ];
        }

        return $lines;
    }

    private function writeLines(Order $order, array $lines): void
    {
        foreach ($lines as $line) {
            $order->orderItems()->create($line + ['line_total' => round($line['quantity'] * $line['unit_price'], 2)]);
        }
        $order->unsetRelation('orderItems');
    }

    private function applyCoupon(Order $order, ?string $code, Merchant $merchant): void
    {
        $code = trim((string) $code);
        if ($code === '') {
            return;
        }

        $coupon = Coupon::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->whereRaw('UPPER(code) = ?', [mb_strtoupper($code)])->lockForUpdate()->first();
        if (! $coupon || ! $coupon->isValid()) {
            throw new OrderException('This coupon code is not valid.', 'coupon_code');
        }

        if ($coupon->per_customer_limit && $order->contact_id) {
            $used = CouponUsage::where('coupon_id', $coupon->id)->where('contact_id', $order->contact_id)->count();
            if ($used >= $coupon->per_customer_limit) {
                throw new OrderException('This coupon has already been used the maximum number of times.', 'coupon_code');
            }
        }

        $subtotal = (float) $order->orderItems()->sum('line_total');
        if ($coupon->min_order_amount && $subtotal < (float) $coupon->min_order_amount) {
            throw new OrderException('This coupon needs a minimum order of '.number_format((float) $coupon->min_order_amount, 2).'.', 'coupon_code');
        }

        $discount = $coupon->calculateDiscount($subtotal);
        $order->coupon_id = $coupon->id;
        $order->discount_amount = $discount;

        CouponUsage::create([
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'contact_id' => $order->contact_id,
            'discount_applied' => $discount,
        ]);
        $coupon->increment('usage_count');
    }

    private function removeCoupon(Order $order): void
    {
        $this->releaseCoupon($order);
        $order->coupon_id = null;
        $order->discount_amount = 0;
    }

    private function releaseCoupon(Order $order): void
    {
        if (! $order->coupon_id) {
            return;
        }
        $deleted = CouponUsage::where('coupon_id', $order->coupon_id)->where('order_id', $order->id)->delete();
        if ($deleted) {
            Coupon::withoutGlobalScope(MerchantScope::class)->whereKey($order->coupon_id)->where('usage_count', '>', 0)->decrement('usage_count');
        }
    }

    /**
     * Totals from the lines. With tax-inclusive prices the tax is the part of
     * the discounted subtotal that is tax; otherwise it is added on top.
     */
    private function recalculate(Order $order, Merchant $merchant): void
    {
        $lines = $order->orderItems()->get();
        $subtotal = round((float) $lines->sum('line_total'), 2);
        $discount = min(round((float) ($order->discount_amount ?? 0), 2), $subtotal);
        $taxable = $subtotal - $discount;
        $rate = (float) ($order->tax_rate ?? 0);

        if ($merchant->tax_inclusive) {
            $tax = $rate > 0 ? round($taxable - $taxable / (1 + $rate / 100), 2) : 0.0;
            $total = $taxable + (float) $order->shipping_cost;
        } else {
            $tax = round($taxable * $rate / 100, 2);
            $total = $taxable + $tax + (float) $order->shipping_cost;
        }

        $order->forceFill([
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'total' => round($total, 2),
            'items' => $lines->map(fn ($l) => [
                'product_id' => $l->product_id,
                'variant_id' => $l->product_variant_id,
                'name' => $l->displayName(),
                'sku' => $l->sku,
                'qty' => $l->quantity,
                'price' => (float) $l->unit_price,
            ])->all(),
        ]);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────

    private function contactFor(Order $order): ?Contact
    {
        return $order->contact_id ? Contact::withoutGlobalScope(MerchantScope::class)->find($order->contact_id) : null;
    }

    private function decrementContactStats(Order $order): void
    {
        $contact = $this->contactFor($order);
        if (! $contact) {
            return;
        }
        $contact->forceFill([
            'total_orders' => max(0, (int) $contact->total_orders - 1),
            'total_spent' => max(0, (float) $contact->total_spent - (float) $order->total),
        ])->save();
    }

    private function notify(Order $order, OrderStatus $status): void
    {
        if (! $status->notifiesCustomer()) {
            return;
        }

        try {
            $this->notifications->sendOrderNotification($order, $status->value);
        } catch (\Throwable $e) {
            // A failed notification must never undo the status change.
            report($e);
        }
    }

    private function label(OrderStatus $status): string
    {
        return strtolower($status->label());
    }
}
