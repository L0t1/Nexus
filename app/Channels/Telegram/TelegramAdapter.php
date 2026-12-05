<?php

namespace App\Channels\Telegram;

use App\Channels\ChannelApiException;
use App\Channels\Contracts\ChannelAdapter;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Message;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class TelegramAdapter implements ChannelAdapter
{
    public function __construct(private TelegramBotApi $api) {}

    public function canSend(): bool
    {
        return true;
    }

    public function send(Channel $channel, Contact $contact, Message $message): ?string
    {
        $token = $this->token($channel);
        $chatId = $contact->external_id;
        $url = $message->media['url'] ?? null;

        if ($message->type === 'image' && $url) {
            $result = $this->api->call($token, 'sendPhoto', array_filter([
                'chat_id' => $chatId,
                'photo' => $url,
                'caption' => $message->body ? mb_substr($message->body, 0, 1024) : null,
            ]));
        } else {
            $result = $this->api->call($token, 'sendMessage', [
                'chat_id' => $chatId,
                'text' => mb_substr((string) $message->body, 0, 4096),
            ]);
        }

        return isset($result['message_id']) ? (string) $result['message_id'] : null;
    }

    public function media(Channel $channel, array $media): ?Response
    {
        $fileId = $media['telegram_file_id'] ?? null;
        if (! $fileId) {
            return null;
        }

        $token = $this->token($channel);
        $file = $this->api->call($token, 'getFile', ['file_id' => $fileId]);
        if (empty($file['file_path'])) {
            return null;
        }

        $download = $this->api->file($token, $file['file_path']);

        return response($download->body(), 200, [
            'Content-Type' => $media['mime_type'] ?? $download->header('Content-Type') ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function disconnect(Channel $channel): void
    {
        try {
            $this->api->call($this->token($channel), 'deleteWebhook');
        } catch (\Throwable $e) {
            Log::info('Telegram deleteWebhook failed', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
        }
    }

    private function token(Channel $channel): string
    {
        $token = $channel->credentials['bot_token'] ?? null;

        if (! $token) {
            throw new ChannelApiException('This Telegram bot has no token. Reconnect it in Channels.', permanent: true, reconnect: true);
        }

        return $token;
    }
}
