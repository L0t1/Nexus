<?php

namespace App\Channels;

use App\Channels\Meta\MetaGraph;
use App\Channels\Telegram\TelegramBotApi;
use App\Enums\ChannelStatus;
use App\Enums\Platform;
use App\Models\Channel;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Connects and disconnects provider accounts. Every account is verified
 * with the provider before it is stored, credentials are always the ones
 * issued for that account (never a platform-wide token), and one provider
 * account can belong to only one merchant.
 */
class ChannelConnector
{
    public const MESSENGER_FIELDS = 'messages,messaging_postbacks,message_deliveries,message_reads';

    public function __construct(
        private MetaGraph $graph,
        private TelegramBotApi $telegram,
        private ChannelRegistry $registry,
    ) {}

    // ── Facebook Pages and Instagram ───────────────────────────────────

    /**
     * Exchange the OAuth code for a long-lived user token and list the
     * Pages it manages. Page tokens obtained with a long-lived user token
     * do not expire.
     *
     * @return array<int, array{id: string, name: string, access_token: string, instagram: ?array}>
     */
    public function metaPagesFromCode(string $code, string $redirectUri): array
    {
        $this->requireMetaApp();

        try {
            $short = $this->graph->get('oauth/access_token', [
                'client_id' => config('services.meta.app_id'),
                'client_secret' => config('services.meta.app_secret'),
                'redirect_uri' => $redirectUri,
                'code' => $code,
            ]);

            $long = $this->graph->get('oauth/access_token', [
                'grant_type' => 'fb_exchange_token',
                'client_id' => config('services.meta.app_id'),
                'client_secret' => config('services.meta.app_secret'),
                'fb_exchange_token' => $short['access_token'] ?? '',
            ]);

            $pages = $this->graph->get('me/accounts', [
                'fields' => 'id,name,access_token,instagram_business_account{id,username}',
                'limit' => 100,
            ], $long['access_token'] ?? $short['access_token'] ?? null);
        } catch (ChannelApiException $e) {
            Log::warning('Meta page connection failed', ['error' => $e->getMessage()]);

            throw new ChannelConnectionException('Facebook did not accept the connection: '.$e->getMessage());
        }

        return collect($pages['data'] ?? [])
            ->filter(fn ($p) => ! empty($p['id']) && ! empty($p['access_token']))
            ->map(fn ($p) => [
                'id' => (string) $p['id'],
                'name' => (string) ($p['name'] ?? $p['id']),
                'access_token' => (string) $p['access_token'],
                'instagram' => isset($p['instagram_business_account']['id']) ? [
                    'id' => (string) $p['instagram_business_account']['id'],
                    'username' => $p['instagram_business_account']['username'] ?? null,
                ] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Connect a Page (and its linked Instagram account, if any).
     *
     * @return array{connected: Channel[], skipped: string[]}
     */
    public function connectPage(Merchant $merchant, array $page): array
    {
        try {
            $this->graph->post("{$page['id']}/subscribed_apps", ['subscribed_fields' => self::MESSENGER_FIELDS], $page['access_token']);
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException("Could not subscribe {$page['name']} to messages: ".$e->getMessage());
        }

        $connected = [$this->upsert($merchant, 'facebook', $page['id'], [
            'label' => $page['name'],
            'credentials' => ['page_token' => $page['access_token']],
            'settings' => ['page_id' => $page['id']],
        ])];
        $skipped = [];

        if ($page['instagram']) {
            try {
                $connected[] = $this->upsert($merchant, 'instagram', $page['instagram']['id'], [
                    'label' => $page['instagram']['username'] ? '@'.$page['instagram']['username'] : $page['name'].' (Instagram)',
                    'credentials' => ['instagram_token' => $page['access_token']],
                    'settings' => ['page_id' => $page['id'], 'username' => $page['instagram']['username']],
                ]);
            } catch (ChannelConnectionException $e) {
                $skipped[] = 'Instagram: '.$e->getMessage();
            }
        }

        return ['connected' => $connected, 'skipped' => $skipped];
    }

    // ── WhatsApp ───────────────────────────────────────────────────────

    /**
     * WhatsApp Embedded Signup. The code is exchanged on the server, and the
     * WhatsApp Business Account and phone number are only accepted if the
     * resulting token was actually granted access to them.
     */
    public function connectWhatsAppEmbedded(Merchant $merchant, string $code, ?string $wabaId, ?string $phoneNumberId): Channel
    {
        $this->requireMetaApp();

        try {
            $token = $this->graph->get('oauth/access_token', [
                'client_id' => config('services.meta.app_id'),
                'client_secret' => config('services.meta.app_secret'),
                'code' => $code,
            ])['access_token'] ?? null;
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException('WhatsApp did not accept the signup code: '.$e->getMessage());
        }

        if (! $token) {
            throw new ChannelConnectionException('WhatsApp did not return an access token.');
        }

        $grantedWabas = $this->grantedWabaIds($token);
        if ($wabaId !== null && $wabaId !== '' && ! in_array($wabaId, $grantedWabas, true)) {
            throw new ChannelConnectionException('That WhatsApp Business Account was not shared with Nexus during signup.');
        }
        $wabaId = $wabaId ?: (count($grantedWabas) === 1 ? $grantedWabas[0] : null);
        if (! $wabaId) {
            throw new ChannelConnectionException('Select exactly one WhatsApp Business Account during signup.');
        }

        return $this->connectWhatsAppNumber($merchant, $token, $wabaId, $phoneNumberId, register: true);
    }

    /**
     * Manual connection with a phone number id and a system-user token for
     * a WhatsApp Business Account that is managed by this Meta app.
     */
    public function connectWhatsAppManual(Merchant $merchant, string $phoneNumberId, string $token, string $wabaId): Channel
    {
        $this->requireMetaApp();

        return $this->connectWhatsAppNumber($merchant, $token, $wabaId, $phoneNumberId, register: false);
    }

    private function connectWhatsAppNumber(Merchant $merchant, string $token, string $wabaId, ?string $phoneNumberId, bool $register): Channel
    {
        try {
            $numbers = $this->graph->get("{$wabaId}/phone_numbers", [
                'fields' => 'id,display_phone_number,verified_name,code_verification_status,quality_rating',
            ], $token)['data'] ?? [];
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException('Could not read the phone numbers of that WhatsApp Business Account: '.$e->getMessage());
        }

        $numbers = collect($numbers);
        $number = $phoneNumberId
            ? $numbers->firstWhere('id', $phoneNumberId)
            : ($numbers->count() === 1 ? $numbers->first() : null);

        if (! $number) {
            throw new ChannelConnectionException($phoneNumberId
                ? 'That phone number does not belong to the WhatsApp Business Account.'
                : 'Select the phone number to connect during signup.');
        }

        try {
            $this->graph->post("{$wabaId}/subscribed_apps", [], $token);
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException('Could not subscribe Nexus to the WhatsApp Business Account: '.$e->getMessage());
        }

        $existing = Channel::withoutGlobalScope(MerchantScope::class)->where('platform', 'whatsapp')->where('external_id', $number['id'])->first();
        $pin = $existing?->credentials['registration_pin'] ?? (string) random_int(100000, 999999);

        $channel = $this->upsert($merchant, 'whatsapp', (string) $number['id'], [
            'label' => $number['verified_name'] ?? $number['display_phone_number'] ?? 'WhatsApp',
            'credentials' => ['whatsapp_token' => $token, 'registration_pin' => $pin],
            'settings' => array_filter([
                'waba_id' => $wabaId,
                'display_phone_number' => $number['display_phone_number'] ?? null,
                'verified_name' => $number['verified_name'] ?? null,
                'catalog_id' => $existing?->settings['catalog_id'] ?? null,
            ]),
        ]);

        if ($register) {
            try {
                $this->graph->post("{$number['id']}/register", ['messaging_product' => 'whatsapp', 'pin' => $pin], $token);
            } catch (ChannelApiException $e) {
                $channel->markActionRequired('Connected, but WhatsApp did not register the number for the Cloud API: '.$e->getMessage());
            }
        }

        return $channel;
    }

    /** @return string[] */
    private function grantedWabaIds(string $token): array
    {
        try {
            $debug = $this->graph->get('debug_token', ['input_token' => $token], $this->graph->appToken());
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException('Could not verify the WhatsApp token: '.$e->getMessage());
        }

        if (($debug['data']['app_id'] ?? null) !== (string) config('services.meta.app_id') || empty($debug['data']['is_valid'])) {
            throw new ChannelConnectionException('The WhatsApp token was not issued to this app.');
        }

        return collect($debug['data']['granular_scopes'] ?? [])
            ->whereIn('scope', ['whatsapp_business_management', 'whatsapp_business_messaging'])
            ->flatMap(fn ($s) => $s['target_ids'] ?? [])
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();
    }

    // ── Telegram ───────────────────────────────────────────────────────

    public function connectTelegram(Merchant $merchant, string $botToken): Channel
    {
        $botToken = trim($botToken);
        if (! preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,64}$/', $botToken)) {
            throw new ChannelConnectionException('That does not look like a Telegram bot token. Copy it from @BotFather.');
        }

        try {
            $bot = $this->telegram->call($botToken, 'getMe');
        } catch (ChannelApiException $e) {
            throw new ChannelConnectionException('Telegram rejected the token: '.$e->getMessage());
        }

        $secret = Str::random(48);
        $channel = $this->upsert($merchant, 'telegram', (string) $bot['id'], [
            'label' => $bot['first_name'] ?? $bot['username'] ?? 'Telegram bot',
            'credentials' => ['bot_token' => $botToken, 'webhook_secret' => $secret],
            'settings' => array_filter(['username' => $bot['username'] ?? null]),
        ]);

        try {
            $this->telegram->call($botToken, 'setWebhook', [
                'url' => route('webhooks.telegram', $channel->ensureWebhookKey()),
                'secret_token' => $secret,
                'allowed_updates' => ['message'],
                'drop_pending_updates' => false,
            ]);
        } catch (ChannelApiException $e) {
            $channel->markActionRequired('Telegram did not accept the webhook URL: '.$e->getMessage().' The app must be reachable over public HTTPS.');
        }

        return $channel;
    }

    // ── Website chat ───────────────────────────────────────────────────

    public function enableWebChat(Merchant $merchant): Channel
    {
        $channel = Channel::withoutGlobalScope(MerchantScope::class)->firstOrNew([
            'platform' => 'webchat',
            'external_id' => 'web-'.$merchant->id,
        ]);

        $channel->forceFill([
            'merchant_id' => $merchant->id,
            'label' => $channel->label ?: 'Website chat',
            'is_active' => true,
            'status' => ChannelStatus::Connected->value,
            'last_error' => null,
            'connected_at' => $channel->connected_at ?? now(),
            'settings' => $channel->settings ?? [
                'title' => $merchant->business_name,
                'greeting' => 'Hi! How can we help you today?',
                'accent_color' => '#6366f1',
                'position' => 'right',
                'allowed_origins' => [],
                'collect_phone' => true,
            ],
        ])->save();

        $channel->ensureWebhookKey();

        return $channel;
    }

    // ── Shared ─────────────────────────────────────────────────────────

    public function disconnect(Channel $channel): void
    {
        $this->registry->for($channel->platform)?->disconnect($channel);

        $channel->forceFill([
            'is_active' => false,
            'status' => ChannelStatus::Disconnected->value,
            'credentials' => null,
            'last_error' => null,
        ])->save();
    }

    /**
     * Create or re-activate the channel for a provider account.
     */
    public function upsert(Merchant $merchant, string $platform, string $externalId, array $attributes): Channel
    {
        return DB::transaction(function () use ($merchant, $platform, $externalId, $attributes) {
            $channel = Channel::withoutGlobalScope(MerchantScope::class)
                ->where('platform', $platform)
                ->where('external_id', $externalId)
                ->lockForUpdate()
                ->first();

            if ($channel && $channel->merchant_id !== $merchant->id) {
                if ($channel->is_active) {
                    throw new ChannelConnectionException('This account is already connected to another Nexus workspace. Disconnect it there first.');
                }

                // Keep the old workspace's history attached to its own row.
                $channel->forceFill([
                    'external_id' => $externalId.'#released-'.$channel->id,
                    'webhook_key' => null,
                ])->save();
                $channel = null;
            }

            $isNewConnection = ! $channel || ! $channel->is_active;
            if ($isNewConnection && Platform::from($platform)->countsTowardLimit() && ! $merchant->entitlements()->canAddChannel()) {
                $limit = $merchant->entitlements()->limit('channels');

                throw new ChannelConnectionException("Your plan includes {$limit} connected ".str('channel')->plural($limit).'. Disconnect one or upgrade to add more.');
            }

            $channel ??= new Channel;
            $channel->forceFill([
                'merchant_id' => $merchant->id,
                'platform' => $platform,
                'external_id' => $externalId,
                'label' => $attributes['label'] ?? $channel->label,
                'credentials' => $attributes['credentials'] ?? $channel->credentials,
                'settings' => array_merge($channel->settings ?? [], $attributes['settings'] ?? []),
                'is_active' => true,
                'status' => ChannelStatus::Connected->value,
                'last_error' => null,
                'connected_at' => now(),
            ])->save();

            return $channel;
        });
    }

    private function requireMetaApp(): void
    {
        if (! MetaGraph::isConfigured()) {
            throw new ChannelConnectionException('Meta channels are not configured on this server (META_APP_ID and META_APP_SECRET).');
        }
    }
}
