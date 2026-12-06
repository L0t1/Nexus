<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnector;
use App\Channels\InboundMessage;
use App\Channels\Meta\MetaWebhookProcessor;
use App\Channels\Telegram\TelegramWebhookProcessor;
use App\Models\Channel;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Services\ConversationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Local development only: feeds a customer message through the same code
 * path a real webhook uses, for a channel the merchant has connected.
 */
class SimulateWebhook extends Command
{
    protected $signature = 'nexus:simulate
        {--merchant= : Merchant id (defaults to the first merchant)}
        {--platform=webchat : webchat, whatsapp, facebook, instagram or telegram}
        {--from=38344123456 : Customer id or phone number}
        {--name=Test Customer : Customer name}
        {--message= : Message text}';

    protected $description = 'Simulate an incoming customer message (local development only)';

    public function handle(
        MetaWebhookProcessor $meta,
        TelegramWebhookProcessor $telegram,
        ConversationService $conversations,
        ChannelConnector $connector,
    ): int {
        if (app()->environment('production')) {
            $this->error('This command is disabled in production.');

            return self::FAILURE;
        }

        $merchant = $this->option('merchant') ? Merchant::find($this->option('merchant')) : Merchant::orderBy('id')->first();
        if (! $merchant) {
            $this->error('No merchant found.');

            return self::FAILURE;
        }

        $platform = $this->option('platform');
        $from = (string) $this->option('from');
        $name = (string) $this->option('name');
        $text = $this->option('message') ?: $this->ask('Message text', 'Dua me porosi ni hoodie te zeze M, Prishtina rr. UCK nr 5, 044 111 222');

        $channel = $platform === 'webchat'
            ? $connector->enableWebChat($merchant)
            : Channel::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)->where('platform', $platform)->where('is_active', true)->first();

        if (! $channel) {
            $this->error("{$merchant->business_name} has no active {$platform} channel. Connect one, or use --platform=webchat.");

            return self::FAILURE;
        }

        $id = Str::random(12);

        $stored = match ($platform) {
            'whatsapp' => $meta->process(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => $channel->external_id],
                'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name]]],
                'messages' => [['from' => $from, 'id' => 'wamid.sim'.$id, 'timestamp' => time(), 'type' => 'text', 'text' => ['body' => $text]]],
            ]]]]]])['messages'] > 0,
            'facebook', 'instagram' => $meta->process(['object' => $platform === 'facebook' ? 'page' : 'instagram', 'entry' => [['id' => $channel->external_id, 'messaging' => [[
                'sender' => ['id' => $from], 'recipient' => ['id' => $channel->external_id], 'timestamp' => now()->getTimestampMs(),
                'message' => ['mid' => 'm_sim'.$id, 'text' => $text],
            ]]]]])['messages'] > 0,
            'telegram' => $telegram->process($channel, ['update_id' => random_int(1, PHP_INT_MAX), 'message' => [
                'message_id' => random_int(1, 1_000_000), 'date' => time(), 'text' => $text,
                'chat' => ['id' => (int) preg_replace('/\D/', '', $from), 'type' => 'private'],
                'from' => ['id' => (int) preg_replace('/\D/', '', $from), 'is_bot' => false, 'first_name' => $name],
            ]]),
            default => $conversations->ingest(new InboundMessage(
                channel: $channel, senderId: 'v_sim_'.$from, externalMessageId: 'sim:'.$id, text: $text, senderName: $name,
            )) !== null,
        };

        $this->info($stored ? "Message stored for {$merchant->business_name} on {$channel->label}." : 'Nothing was stored.');

        return $stored ? self::SUCCESS : self::FAILURE;
    }
}
