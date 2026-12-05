<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Channel adapter platform (Phase 3).
 *
 * - channels.webhook_key: an unguessable per-channel id for providers that
 *   call a per-channel webhook URL (Telegram) and for the website widget.
 * - conversations are keyed by (channel, provider thread id) instead of
 *   (merchant, thread id): ids from different providers can collide.
 * - conversations.last_inbound_at drives the 24-hour reply window shown in
 *   the inbox for Meta channels.
 * - Inbound messages get the 'received' status; 'delivered' is reserved for
 *   outbound delivery receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->string('webhook_key', 64)->nullable()->unique()->after('external_id');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('last_inbound_at')->nullable()->after('last_message_at');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['merchant_id', 'external_thread_id']);
            $table->unique(['channel_id', 'external_thread_id'], 'conversations_channel_thread_unique');
            $table->index(['merchant_id', 'external_thread_id']);
        });

        DB::table('conversations')->update([
            'last_inbound_at' => DB::raw("(SELECT MAX(messages.created_at) FROM messages WHERE messages.conversation_id = conversations.id AND messages.direction = 'inbound')"),
        ]);

        DB::table('messages')->where('direction', 'inbound')->where('status', 'delivered')->update(['status' => 'received']);
    }

    public function down(): void
    {
        DB::table('messages')->where('direction', 'inbound')->where('status', 'received')->update(['status' => 'delivered']);

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique('conversations_channel_thread_unique');
            $table->dropIndex(['merchant_id', 'external_thread_id']);
            $table->unique(['merchant_id', 'external_thread_id']);
            $table->dropColumn('last_inbound_at');
        });

        Schema::table('channels', function (Blueprint $table) {
            $table->dropUnique(['webhook_key']);
            $table->dropColumn('webhook_key');
        });
    }
};
