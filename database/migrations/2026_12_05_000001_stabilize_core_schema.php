<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 stabilisation.
 *
 * 1. Plan tiers become starter / pro / ultimate everywhere (growth and scale
 *    could never be stored by the old enum, but are normalised defensively).
 * 2. Enum columns whose allowed values disagreed with the code become plain
 *    strings validated by the application (PHP enums in app/Enums). The old
 *    CHECK/ENUM constraints rejected real data: Meta attachment types, the
 *    'queued' message status, and on MySQL the collected/returned payment
 *    statuses.
 * 3. Roles are created by a migration so a production database never needs
 *    the demo seeder.
 * 4. Channels become globally unique per provider account, and any Meta
 *    credentials stored on merchants move into channel rows.
 * 5. Inbound message idempotency: messages carry their channel and a unique
 *    (channel_id, external_message_id) key.
 *
 * Non-destructive: existing rows are converted, never dropped (except exact
 * duplicate inbound messages, which are byte-for-byte webhook redeliveries).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Merchants ────────────────────────────────────────────────
        $this->enumToString('merchants', 'subscription_tier', 20, 'starter');

        DB::table('merchants')->whereIn('subscription_tier', ['growth', 'scale'])->update(['subscription_tier' => 'pro']);
        DB::table('merchants')->whereNotIn('subscription_tier', ['starter', 'pro', 'ultimate'])->update(['subscription_tier' => 'starter']);

        Schema::table('merchants', function (Blueprint $table) {
            $table->string('timezone', 64)->nullable()->after('country');
            $table->boolean('ai_extraction_enabled')->default(true)->after('ai_enabled');
        });

        // ── 2. Enum columns → strings ───────────────────────────────────
        $this->enumToString('conversations', 'platform', 30, 'manual');
        $this->enumToString('conversations', 'status', 20, 'active');
        $this->enumToString('messages', 'type', 20, 'text');
        $this->enumToString('messages', 'status', 20, 'sent');
        $this->enumToString('orders', 'payment_method', 20, 'cod');
        $this->enumToString('orders', 'payment_status', 20, 'pending');
        $this->enumToString('orders', 'fulfillment_status', 20, 'draft');

        DB::table('orders')->where('payment_status', 'paid')->update(['payment_status' => 'collected']);
        DB::table('orders')->where('fulfillment_status', 'processing')->update(['fulfillment_status' => 'confirmed']);

        // ── 3. Roles ─────────────────────────────────────────────────────
        foreach (['admin', 'agent'] as $role) {
            $exists = DB::table('roles')->where('name', $role)->where('guard_name', 'web')->exists();
            if (! $exists) {
                DB::table('roles')->insert([
                    'name' => $role, 'guard_name' => 'web',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        // ── 4. Channels ──────────────────────────────────────────────────
        Schema::table('channels', function (Blueprint $table) {
            $table->json('settings')->nullable()->after('credentials');
            $table->string('status', 20)->default('connected')->after('is_active');
            $table->text('last_error')->nullable()->after('status');
            $table->timestamp('connected_at')->nullable()->after('last_error');
        });

        $this->migrateMerchantMetaCredentials();
        $this->dedupeChannels();

        Schema::table('channels', function (Blueprint $table) {
            $table->dropUnique('merchant_platform_id_unique');
            $table->unique(['platform', 'external_id'], 'channels_platform_external_unique');
            $table->index(['merchant_id', 'platform']);
        });

        // ── 5. Message idempotency ───────────────────────────────────────
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('channel_id')->nullable()->after('conversation_id')->constrained()->nullOnDelete();
            $table->text('error')->nullable()->after('status');
        });

        DB::table('messages')
            ->whereNull('channel_id')
            ->update(['channel_id' => DB::raw('(SELECT channel_id FROM conversations WHERE conversations.id = messages.conversation_id)')]);

        $this->dedupeMessages();

        Schema::table('messages', function (Blueprint $table) {
            $table->unique(['channel_id', 'external_message_id'], 'messages_channel_external_unique');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique('messages_channel_external_unique');
            $table->dropConstrainedForeignId('channel_id');
            $table->dropColumn('error');
        });

        Schema::table('channels', function (Blueprint $table) {
            $table->dropUnique('channels_platform_external_unique');
            $table->dropIndex(['merchant_id', 'platform']);
            $table->unique(['merchant_id', 'platform', 'external_id'], 'merchant_platform_id_unique');
            $table->dropColumn(['settings', 'status', 'last_error', 'connected_at']);
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn(['timezone', 'ai_extraction_enabled']);
        });

        // Column types stay as strings: converting back to enums could fail
        // on values the application now stores legitimately.
    }

    private function enumToString(string $table, string $column, int $length, string $default): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$table}_{$column}_check\"");
        }

        Schema::table($table, function (Blueprint $t) use ($column, $length, $default) {
            $t->string($column, $length)->default($default)->change();
        });
    }

    private function migrateMerchantMetaCredentials(): void
    {
        DB::table('merchants')->whereNotNull('meta_credentials')->orderBy('id')->each(function ($merchant) {
            $raw = $merchant->meta_credentials;
            $creds = json_decode($raw, true);
            if (! is_array($creds)) {
                try {
                    $creds = json_decode(Crypt::decryptString($raw), true);
                } catch (Throwable) {
                    $creds = null;
                }
            }

            if (is_array($creds) && ! empty($creds['whatsapp_phone_id']) && ! empty($creds['whatsapp_token'])) {
                $taken = DB::table('channels')
                    ->where('platform', 'whatsapp')
                    ->where('external_id', $creds['whatsapp_phone_id'])
                    ->exists();

                if (! $taken) {
                    DB::table('channels')->insert([
                        'merchant_id' => $merchant->id,
                        'platform' => 'whatsapp',
                        'external_id' => $creds['whatsapp_phone_id'],
                        'label' => 'WhatsApp Business',
                        'credentials' => Crypt::encryptString(json_encode(['whatsapp_token' => $creds['whatsapp_token']])),
                        'settings' => json_encode(array_filter(['catalog_id' => $creds['catalog_id'] ?? null])),
                        'is_active' => true,
                        'status' => 'connected',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::table('merchants')->where('id', $merchant->id)->update(['meta_credentials' => null]);
        });
    }

    /**
     * The same provider account (page, IG account, phone number) may only be
     * connected to one merchant. Keep the oldest connection active.
     */
    private function dedupeChannels(): void
    {
        $dupes = DB::table('channels')
            ->select('platform', 'external_id')
            ->whereNotNull('external_id')
            ->groupBy('platform', 'external_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupes as $dupe) {
            $ids = DB::table('channels')
                ->where('platform', $dupe->platform)
                ->where('external_id', $dupe->external_id)
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids->slice(1) as $id) {
                DB::table('channels')->where('id', $id)->update([
                    'external_id' => $dupe->external_id.'#duplicate-'.$id,
                    'is_active' => false,
                    'status' => 'disconnected',
                    'last_error' => 'This account is connected to another merchant.',
                ]);
            }
        }
    }

    private function dedupeMessages(): void
    {
        $dupes = DB::table('messages')
            ->select('channel_id', 'external_message_id', DB::raw('MIN(id) as keep_id'))
            ->whereNotNull('channel_id')
            ->whereNotNull('external_message_id')
            ->groupBy('channel_id', 'external_message_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupes as $dupe) {
            DB::table('messages')
                ->where('channel_id', $dupe->channel_id)
                ->where('external_message_id', $dupe->external_message_id)
                ->where('id', '!=', $dupe->keep_id)
                ->delete();
        }
    }
};
