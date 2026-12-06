<?php

namespace App\Http\Controllers\Api;

use App\Channels\Meta\MetaWebhookProcessor;
use App\Channels\Telegram\TelegramWebhookProcessor;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Scopes\MerchantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class WebhookController extends Controller
{
    /**
     * Meta webhook verification handshake (GET).
     */
    public function verify(Request $request): Response
    {
        $verifyToken = config('services.meta.verify_token');

        if (! $verifyToken) {
            Log::critical('META_VERIFY_TOKEN is not configured. Webhook verification refused.');

            return response('Webhook verification is not configured.', 503);
        }

        // PHP turns "hub.mode" into "hub_mode".
        if ($request->query('hub_mode') === 'subscribe'
            && hash_equals($verifyToken, (string) $request->query('hub_verify_token', ''))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Meta webhook events (Messenger, Instagram, WhatsApp). One endpoint
     * serves all three; /whatsapp is kept for apps configured earlier.
     */
    public function receive(Request $request, MetaWebhookProcessor $processor): JsonResponse
    {
        $secret = config('services.meta.app_secret');

        if (! $secret) {
            Log::critical('META_APP_SECRET is not configured. Meta webhooks are refused.');

            return response()->json(['error' => 'Webhook signature cannot be verified.'], 503);
        }

        if (! $this->validMetaSignature($request->getContent(), $request->header('X-Hub-Signature-256'), $secret)) {
            Log::warning('Invalid Meta webhook signature');

            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        try {
            $stats = $processor->process($payload);
            Log::info('Meta webhook processed', ['object' => $payload['object'] ?? null] + $stats);
        } catch (\Throwable $e) {
            // Returning 500 makes Meta retry; ingestion is idempotent.
            report($e);

            return response()->json(['error' => 'Processing failed'], 500);
        }

        return response()->json(['status' => 'received']);
    }

    /**
     * Telegram bot updates. Each bot has its own URL key, and Telegram echoes
     * the per-bot secret set with setWebhook in a header.
     */
    public function telegram(Request $request, string $key, TelegramWebhookProcessor $processor): JsonResponse
    {
        $channel = Channel::withoutGlobalScope(MerchantScope::class)
            ->where('platform', 'telegram')
            ->where('webhook_key', $key)
            ->where('is_active', true)
            ->first();

        $expected = $channel?->credentials['webhook_secret'] ?? null;
        $given = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (! $channel || ! $expected || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        try {
            $processor->process($channel, $request->json()->all());
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Processing failed'], 500);
        }

        return response()->json(['ok' => true]);
    }

    private function validMetaSignature(string $payload, ?string $signature, string $secret): bool
    {
        if (! $signature || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $payload, $secret), $signature);
    }
}
