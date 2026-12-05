<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled messages are now actually sent by `messages:send-scheduled`.
 * Record which message they became, or why they could not be sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_messages', function (Blueprint $table) {
            $table->foreignId('message_id')->nullable()->after('conversation_id')->constrained('messages')->nullOnDelete();
            $table->string('error', 500)->nullable()->after('sent_at');
        });

        Schema::table('follow_up_logs', function (Blueprint $table) {
            $table->foreignId('message_id')->nullable()->after('contact_id')->constrained('messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('follow_up_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('message_id');
        });

        Schema::table('scheduled_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('message_id');
            $table->dropColumn('error');
        });
    }
};
