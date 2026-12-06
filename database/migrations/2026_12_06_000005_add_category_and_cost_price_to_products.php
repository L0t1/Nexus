<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: two nullable columns, so existing products keep working unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('category', 100)->nullable()->after('description');
            $table->decimal('cost_price', 10, 2)->nullable()->after('price');
            $table->index(['merchant_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['merchant_id', 'category']);
            $table->dropColumn(['category', 'cost_price']);
        });
    }
};
