<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders, inventory and delivery.
 *
 * Additive only: no column or row is dropped. Existing orders keep their
 * `items` JSON (still written as a snapshot) and get matching order_items
 * rows. `stock_state` records what the order has done to stock so far, so
 * orders created before this migration (which never reserved anything) are
 * handled correctly when they move on:
 *   none      nothing reserved or deducted yet
 *   reserved  quantities held against available stock
 *   consumed  quantities deducted from stock on hand
 *   released  nothing held any more (cancelled or returned)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->integer('reserved')->default(0)->after('stock');
            $table->boolean('track_stock')->default(true)->after('reserved');
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('sku')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->integer('stock')->default(0);
            $table->integer('reserved')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['product_id', 'position']);
            $table->index(['merchant_id', 'sku']);
        });

        Schema::create('couriers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 50)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->decimal('fee_per_parcel', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['merchant_id', 'is_active']);
        });

        Schema::create('courier_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->nullable();
            $table->date('settled_on');
            $table->unsignedInteger('order_count')->default(0);
            $table->decimal('expected_amount', 12, 2)->default(0);
            $table->decimal('fees_amount', 12, 2)->default(0);
            $table->decimal('received_amount', 12, 2)->default(0);
            $table->decimal('difference', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'settled_on']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('source', 20)->default('manual')->after('created_by');
            $table->string('idempotency_key', 80)->nullable()->after('source');
            $table->string('stock_state', 12)->default('none')->after('fulfillment_status');
            $table->foreignId('courier_id')->nullable()->after('courier_provider')->constrained()->nullOnDelete();
            $table->foreignId('courier_settlement_id')->nullable()->after('courier_id')->constrained()->nullOnDelete();
            $table->decimal('courier_fee', 10, 2)->nullable()->after('courier_settlement_id');
            $table->timestamp('confirmed_at')->nullable()->after('stock_state');
            $table->timestamp('cancelled_at')->nullable()->after('delivered_at');
            $table->timestamp('returned_at')->nullable()->after('cancelled_at');
            $table->timestamp('paid_at')->nullable()->after('payment_status');
            $table->timestamp('settled_at')->nullable()->after('paid_at');
            $table->string('cancel_reason', 500)->nullable()->after('returned_at');

            $table->unique(['merchant_id', 'idempotency_key']);
            $table->index(['merchant_id', 'courier_id', 'courier_settlement_id']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('variant_name')->nullable();
            $table->string('sku')->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 10, 2);
            $table->decimal('line_total', 12, 2);
            // Exact stock this line holds or has taken, so reversing it never
            // touches another order's stock.
            $table->unsignedInteger('stock_reserved')->default(0);
            $table->unsignedInteger('stock_deducted')->default(0);
            $table->timestamps();

            $table->index('product_id');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->integer('stock_change')->default(0);
            $table->integer('reserved_change')->default(0);
            $table->integer('stock_after');
            $table->integer('reserved_after');
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['merchant_id', 'product_id', 'created_at']);
        });

        $this->backfillOrders();
    }

    private function backfillOrders(): void
    {
        DB::table('orders')->whereIn('fulfillment_status', ['delivered'])->update(['stock_state' => 'consumed']);
        DB::table('orders')->whereIn('fulfillment_status', ['returned', 'cancelled'])->update(['stock_state' => 'released']);
        DB::table('orders')->where('fulfillment_status', '!=', 'draft')->whereNull('confirmed_at')
            ->update(['confirmed_at' => DB::raw('created_at')]);
        DB::table('orders')->where('is_ai_generated', true)->update(['source' => 'ai']);
        DB::table('orders')->where('is_ai_generated', false)->whereNotNull('conversation_id')->update(['source' => 'inbox']);
        DB::table('orders')->where('fulfillment_status', 'delivered')->where('payment_status', 'collected')
            ->whereNull('paid_at')->update(['paid_at' => DB::raw('delivered_at')]);

        DB::table('orders')->orderBy('id')->select(['id', 'merchant_id', 'items', 'fulfillment_status', 'created_at'])->chunk(200, function ($orders) {
            $rows = [];
            foreach ($orders as $order) {
                $items = json_decode($order->items ?? '[]', true);
                if (! is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $qty = max(1, (int) ($item['qty'] ?? $item['quantity'] ?? 1));
                    $price = round((float) ($item['price'] ?? 0), 2);
                    $productId = isset($item['product_id']) && DB::table('products')
                        ->where('id', $item['product_id'])->where('merchant_id', $order->merchant_id)->exists()
                        ? (int) $item['product_id'] : null;

                    $rows[] = [
                        'order_id' => $order->id,
                        'product_id' => $productId,
                        'product_variant_id' => null,
                        'name' => mb_substr((string) ($item['name'] ?? 'Item'), 0, 255),
                        'variant_name' => null,
                        'sku' => isset($item['sku']) ? mb_substr((string) $item['sku'], 0, 255) : null,
                        'quantity' => $qty,
                        'unit_price' => $price,
                        'line_total' => round($qty * $price, 2),
                        'stock_reserved' => 0,
                        // The previous code deducted stock when an order was delivered.
                        'stock_deducted' => $productId && $order->fulfillment_status === 'delivered' ? $qty : 0,
                        'created_at' => $order->created_at,
                        'updated_at' => $order->created_at,
                    ];
                }
            }
            if ($rows) {
                DB::table('order_items')->insert($rows);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('order_items');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['merchant_id', 'idempotency_key']);
            $table->dropIndex(['merchant_id', 'courier_id', 'courier_settlement_id']);
            $table->dropConstrainedForeignId('courier_settlement_id');
            $table->dropConstrainedForeignId('courier_id');
            $table->dropColumn([
                'source', 'idempotency_key', 'stock_state', 'courier_fee', 'confirmed_at',
                'cancelled_at', 'returned_at', 'paid_at', 'settled_at', 'cancel_reason',
            ]);
        });

        Schema::dropIfExists('courier_settlements');
        Schema::dropIfExists('couriers');
        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['reserved', 'track_stock']);
        });
    }
};
