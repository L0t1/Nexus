<?php

namespace App\Channels\Telegram;

use App\Channels\ChannelApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Telegram Bot API client. The bot token is part of every URL, so URLs
 * built here are never logged or sent to the browser.
 */
class TelegramBotApi
{
    public const BASE = 'https://api.telegram.org';

    public function call(string $token, string $method, array $params = []): mixed
    {
        try {
            $response = Http::acceptJson()->timeout(15)->post(self::BASE."/bot{$token}/{$method}", $params);
        } catch (ConnectionException) {
            throw new ChannelApiException('Could not reach Telegram.');
        }

        $data = $response->json() ?? [];

        if (! $response->successful() || empty($data['ok'])) {
            $status = $response->status();
            $description = $data['description'] ?? "HTTP {$status}";

            throw new ChannelApiException(
                message: 'Telegram: '.$description,
                httpStatus: $status,
                providerCode: isset($data['error_code']) ? (string) $data['error_code'] : null,
                permanent: in_array($status, [400, 401, 403, 404], true),
                reconnect: in_array($status, [401, 404], true),
            );
        }

        return $data['result'] ?? null;
    }

    public function file(string $token, string $filePath): Response
    {
        try {
            $response = Http::timeout(30)->get(self::BASE."/file/bot{$token}/".ltrim($filePath, '/'));
        } catch (ConnectionException) {
            throw new ChannelApiException('Could not reach Telegram.');
        }

        if (! $response->successful()) {
            throw new ChannelApiException('Telegram file download failed.', $response->status());
        }

        return $response;
    }
}
