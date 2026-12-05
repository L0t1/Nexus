<?php

namespace App\Channels\Meta;

use App\Channels\ChannelApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for the Meta Graph API (Messenger, Instagram messaging,
 * WhatsApp Cloud API). The API version is configurable because Meta retires
 * each version about two years after release.
 */
class MetaGraph
{
    public static function version(): string
    {
        return config('services.meta.graph_version') ?: 'v26.0';
    }

    public static function baseUrl(): string
    {
        return 'https://graph.facebook.com/'.self::version();
    }

    public static function dialogUrl(): string
    {
        return 'https://www.facebook.com/'.self::version().'/dialog/oauth';
    }

    public static function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'));
    }

    public function appToken(): string
    {
        return config('services.meta.app_id').'|'.config('services.meta.app_secret');
    }

    public function get(string $path, array $query = [], ?string $token = null): array
    {
        return $this->send('get', $path, $query, $token);
    }

    public function post(string $path, array $data = [], ?string $token = null): array
    {
        return $this->send('post', $path, $data, $token);
    }

    public function delete(string $path, array $data = [], ?string $token = null): array
    {
        return $this->send('delete', $path, $data, $token);
    }

    /** Download a binary resource (WhatsApp media) with the channel token. */
    public function download(string $url, string $token): Response
    {
        try {
            $response = $this->client($token)->timeout(30)->get($url);
        } catch (ConnectionException $e) {
            throw new ChannelApiException('Could not reach Meta: '.$e->getMessage());
        }

        if (! $response->successful()) {
            throw $this->toException($response);
        }

        return $response;
    }

    private function send(string $method, string $path, array $data, ?string $token): array
    {
        $url = str_starts_with($path, 'https://') ? $path : self::baseUrl().'/'.ltrim($path, '/');

        try {
            $response = $this->client($token)->{$method}($url, $data);
        } catch (ConnectionException $e) {
            throw new ChannelApiException('Could not reach Meta: '.$e->getMessage());
        }

        if (! $response->successful()) {
            throw $this->toException($response);
        }

        return $response->json() ?? [];
    }

    private function client(?string $token): PendingRequest
    {
        $client = Http::acceptJson()->timeout(15)->retry(2, 500, function ($e) {
            return $e instanceof ConnectionException;
        }, throw: false);

        return $token ? $client->withToken($token) : $client;
    }

    /**
     * Map Graph API errors. Codes: 190 invalid/expired token, 10 and 200-299
     * permission errors, 4/17/32/613/80007/130429 rate limits, 131047 outside
     * the WhatsApp 24-hour window, 10/2018278 outside the Messenger window,
     * 131026/131051 undeliverable message.
     */
    public function toException(Response $response): ChannelApiException
    {
        $error = $response->json('error') ?? [];
        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        $message = match (true) {
            $code === 131047 => 'More than 24 hours have passed since the customer last wrote. WhatsApp only delivers approved template messages until they write again.',
            $subcode === 2018278 => 'This reply is outside the 24-hour messaging window. The customer has to write again before you can reply.',
            default => $error['error_user_msg'] ?? $error['message'] ?? ('HTTP '.$response->status()),
        };

        $reconnect = $code === 190 || ($code >= 200 && $code <= 299) || $code === 102;
        $rateLimited = in_array($code, [4, 17, 32, 613, 80007, 130429, 131048, 131056], true);
        $permanent = $reconnect
            || in_array($code, [100, 131026, 131047, 131051, 131052, 131053, 131008, 131009, 551, 2018278], true)
            || in_array($subcode, [2018278, 2018108, 1545041], true)
            || ($response->status() >= 400 && $response->status() < 500 && ! $rateLimited && $response->status() !== 429);

        return new ChannelApiException(
            message: $message,
            httpStatus: $response->status(),
            providerCode: $code ? (string) $code : null,
            permanent: $permanent && ! $rateLimited,
            reconnect: $reconnect,
        );
    }
}
