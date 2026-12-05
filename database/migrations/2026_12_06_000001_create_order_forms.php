<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hosted order forms: a public page at /f/{slug} where customers order
 * without chatting. Submissions become orders with source "form".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 80)->unique();
            $table->string('title');
            $table->text('description')->nullable();
            // null = every visible product; otherwise a list of product ids.
            $table->json('product_ids')->nullable();
            $table->json('payment_methods')->nullable();
            $table->decimal('shipping_cost', 10, 2)->default(0);
            $table->decimal('free_shipping_over', 10, 2)->nullable();
            $table->boolean('auto_confirm')->default(false);
            $table->boolean('ask_email')->default(false);
            $table->text('success_message')->nullable();
            $table->string('accent_color', 7)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('submissions_count')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['merchant_id', 'is_active']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('order_form_id')->nullable()->after('source')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_form_id');
        });
        Schema::dropIfExists('order_forms');
    }
};
