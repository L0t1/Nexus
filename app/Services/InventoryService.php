<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Exceptions\OrderException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\MerchantScope;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every change to stock goes through here and is written to stock_movements.
 *
 * Callers that change several rows (an order with several lines) must call
 * these methods inside a database transaction; rows are locked in id order
 * so two orders for the same products cannot deadlock or oversell.
 *
 * Products with variants: the variant rows hold the real numbers and the
 * product's stock and reserved columns are kept equal to their sums.
 */
class InventoryService
{
    /** Hold stock for each line of a confirmed order. Fails if any line is short. */
    public function reserve(Order $order, ?User $user = null): void
    {
        $this->withLockedLines($order, function (OrderItem $line, ?Product $product, ?ProductVariant $variant) use ($order, $user) {
            if (! $product || ! $product->track_stock || $line->stock_reserved > 0 || $line->stock_deducted > 0) {
                return;
            }

            $this->guardVariantChoice($product, $variant, $line);
            $row = $variant ?? $product;
            if ($row->stock - $row->reserved < $line->quantity) {
                throw OrderException::insufficientStock($line->displayName(), max(0, $row->stock - $row->reserved));
            }

            $this->apply($product, $variant, 0, $line->quantity, StockMovementType::Reserve, $order, $user);
            $line->forceFill(['stock_reserved' => $line->quantity])->save();
        });
    }

    /** Give back stock held for an order that will not ship. */
    public function release(Order $order, ?User $user = null): void
    {
        $this->withLockedLines($order, function (OrderItem $line, ?Product $product, ?ProductVariant $variant) use ($order, $user) {
            if ($line->stock_reserved === 0) {
                return;
            }
            if ($product) {
                $this->apply($product, $variant, 0, -$line->stock_reserved, StockMovementType::Release, $order, $user);
            }
            $line->forceFill(['stock_reserved' => 0])->save();
        });
    }

    /**
     * Take the goods off stock on hand when the order ships. Lines that were
     * reserved use their reservation. Lines of orders created before
     * reservations existed are deducted without an availability check,
     * because the parcel has already left; stock can then go below zero,
     * which the Products page shows.
     */
    public function consume(Order $order, ?User $user = null): void
    {
        $this->withLockedLines($order, function (OrderItem $line, ?Product $product, ?ProductVariant $variant) use ($order, $user) {
            if (! $product || $line->stock_deducted > 0) {
                return;
            }
            if ($line->stock_reserved === 0 && (! $product->track_stock || $this->needsVariant($product, $variant))) {
                return;
            }

            $this->apply($product, $variant, -$line->quantity, -$line->stock_reserved, StockMovementType::Sale, $order, $user);
            $line->forceFill(['stock_reserved' => 0, 'stock_deducted' => $line->quantity])->save();
        });
    }

    /** Put returned goods back on hand. */
    public function restock(Order $order, ?User $user = null): void
    {
        $this->withLockedLines($order, function (OrderItem $line, ?Product $product, ?ProductVariant $variant) use ($order, $user) {
            if ($line->stock_deducted === 0) {
                return;
            }
            if ($product) {
                $this->apply($product, $variant, $line->stock_deducted, 0, StockMovementType::Return, $order, $user);
            }
            $line->forceFill(['stock_deducted' => 0])->save();
        });
    }

    /** Set stock on hand to a counted number, recording the difference. */
    public function setStock(Product $product, ?ProductVariant $variant, int $newStock, ?User $user, ?string $note = null, StockMovementType $type = StockMovementType::Adjustment): ?StockMovement
    {
        return DB::transaction(function () use ($product, $variant, $newStock, $user, $note, $type) {
            [$product, $variant] = $this->lockOne($product, $variant);
            $row = $variant ?? $product;
            $change = $newStock - $row->stock;
            if ($change === 0) {
                return null;
            }

            return $this->apply($product, $variant, $change, 0, $type, null, $user, $note);
        });
    }

    /**
     * After variants were added, edited or removed, make the product's
     * numbers equal the sums over its variants.
     */
    public function syncProductTotals(Product $product): void
    {
        $sums = ProductVariant::withoutGlobalScope(MerchantScope::class)->where('product_id', $product->id)
            ->selectRaw('COALESCE(SUM(stock),0) as stock, COALESCE(SUM(reserved),0) as reserved')->first();

        Product::withoutGlobalScope(MerchantScope::class)->whereKey($product->id)->update([
            'stock' => (int) $sums->stock,
            'reserved' => (int) $sums->reserved,
        ]);
    }

    // ─── Internals ──────────────────────────────────────────────────────

    /**
     * Locks the products and variants of the order's lines (in id order) and
     * calls $fn for each line with fresh, locked rows.
     *
     * @param  callable(OrderItem, ?Product, ?ProductVariant): void  $fn
     */
    private function withLockedLines(Order $order, callable $fn): void
    {
        DB::transaction(function () use ($order, $fn) {
            /** @var Collection<int, OrderItem> $lines */
            $lines = $order->orderItems()->get();
            $productIds = $lines->pluck('product_id')->filter()->unique()->sort()->values();
            $variantIds = $lines->pluck('product_variant_id')->filter()->unique()->sort()->values();

            $products = Product::withoutGlobalScope(MerchantScope::class)->withTrashed()
                ->where('merchant_id', $order->merchant_id)
                ->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variants = ProductVariant::withoutGlobalScope(MerchantScope::class)->withTrashed()
                ->where('merchant_id', $order->merchant_id)
                ->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($lines as $line) {
                $product = $line->product_id ? $products->get($line->product_id) : null;
                $variant = $line->product_variant_id ? $variants->get($line->product_variant_id) : null;
                if ($variant && $product && $variant->product_id !== $product->id) {
                    $variant = null;
                }
                $fn($line, $product, $variant);
            }
        });
    }

    /** @return array{0: Product, 1: ?ProductVariant} */
    private function lockOne(Product $product, ?ProductVariant $variant): array
    {
        $product = Product::withoutGlobalScope(MerchantScope::class)->withTrashed()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        if ($variant) {
            $variant = ProductVariant::withoutGlobalScope(MerchantScope::class)->withTrashed()->whereKey($variant->id)->lockForUpdate()->firstOrFail();
        }

        return [$product, $variant];
    }

    private function needsVariant(Product $product, ?ProductVariant $variant): bool
    {
        return ! $variant && ProductVariant::withoutGlobalScope(MerchantScope::class)->where('product_id', $product->id)->exists();
    }

    private function guardVariantChoice(Product $product, ?ProductVariant $variant, OrderItem $line): void
    {
        if ($this->needsVariant($product, $variant)) {
            throw new OrderException("Choose a variant for \"{$line->name}\" before confirming.", 'items');
        }
    }

    /** Apply a change to a locked product (and variant) and record it. */
    private function apply(Product $product, ?ProductVariant $variant, int $stockChange, int $reservedChange, StockMovementType $type, ?Order $order, ?User $user, ?string $note = null): StockMovement
    {
        $row = $variant ?? $product;
        // Never let a reservation count go negative, whatever happened before.
        $reservedChange = max($reservedChange, -$row->reserved);

        $row->forceFill([
            'stock' => $row->stock + $stockChange,
            'reserved' => $row->reserved + $reservedChange,
        ])->save();

        if ($variant) {
            $product->forceFill([
                'stock' => $product->stock + $stockChange,
                'reserved' => max(0, $product->reserved + $reservedChange),
            ])->save();
        }

        return StockMovement::withoutGlobalScope(MerchantScope::class)->create([
            'merchant_id' => $product->merchant_id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'order_id' => $order?->id,
            'user_id' => $user?->id,
            'type' => $type->value,
            'stock_change' => $stockChange,
            'reserved_change' => $reservedChange,
            'stock_after' => $row->stock,
            'reserved_after' => $row->reserved,
            'note' => $note ?? ($order ? "Order {$order->order_number}" : null),
        ]);
    }
}
