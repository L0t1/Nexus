<?php

namespace App\Channels\Telegram;

use App\Channels\InboundMessage;
use App\Models\Channel;
use App\Services\ConversationService;
use Carbon\CarbonImmutable;

/**
 * Telegram Bot API updates for one bot (channel). Only private chats are
 * handled: group conversations are not customer conversations.
 */
class TelegramWebhookProcessor
{
    public function __construct(private ConversationService $conversations) {}

    public function process(Channel $channel, array $update): bool
    {
        $msg = $update['message'] ?? null;

        if (! $msg || ($msg['chat']['type'] ?? null) !== 'private' || ! empty($msg['from']['is_bot'])) {
            return false;
        }

        $chatId = (string) $msg['chat']['id'];
        $from = $msg['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: ($from['username'] ?? null);

        [$type, $text, $media] = $this->content($msg);

        $stored = $this->conversations->ingest(new InboundMessage(
            channel: $channel,
            senderId: $chatId,
            // message_id is only unique per chat.
            externalMessageId: $chatId.':'.$msg['message_id'],
            type: $type,
            text: $text,
            media: $media,
            senderName: $name,
            senderPhone: isset($msg['contact']['phone_number']) && (string) ($msg['contact']['user_id'] ?? '') === (string) ($from['id'] ?? '')
                ? $this->normalisePhone($msg['contact']['phone_number'])
                : null,
            sentAt: isset($msg['date']) ? CarbonImmutable::createFromTimestamp((int) $msg['date']) : null,
        ));

        return $stored !== null;
    }

    /** @return array{0: string, 1: ?string, 2: ?array} */
    private function content(array $msg): array
    {
        if (isset($msg['text'])) {
            $text = $msg['text'];
            // The bot's start command carries no customer content.
            if (str_starts_with($text, '/start')) {
                $text = 'Started a conversation.';
            }

            return ['text', $text, null];
        }

        if (! empty($msg['photo'])) {
            $largest = collect($msg['photo'])->sortByDesc('file_size')->first();

            return ['image', $msg['caption'] ?? null, ['telegram_file_id' => $largest['file_id'], 'mime_type' => 'image/jpeg']];
        }

        foreach (['voice' => 'audio', 'audio' => 'audio', 'video' => 'video', 'video_note' => 'video', 'document' => 'document', 'sticker' => 'sticker'] as $key => $type) {
            if (isset($msg[$key]['file_id'])) {
                return [$type, $msg['caption'] ?? ($msg[$key]['file_name'] ?? null), array_filter([
                    'telegram_file_id' => $msg[$key]['file_id'],
                    'mime_type' => $msg[$key]['mime_type'] ?? null,
                    'filename' => $msg[$key]['file_name'] ?? null,
                ])];
            }
        }

        if (isset($msg['location'])) {
            $lat = $msg['location']['latitude'];
            $lng = $msg['location']['longitude'];

            return ['location', null, ['latitude' => $lat, 'longitude' => $lng, 'url' => "https://maps.google.com/?q={$lat},{$lng}"]];
        }

        if (isset($msg['contact'])) {
            return ['text', 'Shared contact: '.trim(($msg['contact']['first_name'] ?? '').' '.($msg['contact']['phone_number'] ?? '')), null];
        }

        return ['text', '[Unsupported Telegram message]', null];
    }

    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return '+'.$digits;
    }
}
