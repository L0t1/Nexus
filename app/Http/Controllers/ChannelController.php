<?php

namespace App\Http\Controllers;

use App\Channels\ChannelConnectionException;
use App\Channels\ChannelConnector;
use App\Channels\Meta\MetaGraph;
use App\Models\ActivityLog;
use App\Models\Channel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connecting and managing messaging channels. Admin only.
 */
class ChannelController extends Controller
{
    public function __construct(private ChannelConnector $connector) {}

    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;
        $entitlements = $merchant->entitlements();

        $channels = $merchant->channels()
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('platform', 'webchat'))
            ->orderBy('platform')
            ->get();

        $webchat = $channels->firstWhere('platform', 'webchat');

        return Inertia::render('Channels/Index', [
            'channels' => $channels->reject(fn ($c) => $c->platform === 'webchat')->map->toPublicArray()->values(),
            'webchat' => $webchat ? [
                ...$webchat->toPublicArray(),
                'key' => $webchat->webhook_key,
                'script_url' => asset('widget/nexus-chat.js'),
                'api_base' => url('/api/widget'),
            ] : null,
            'limits' => [
                'channels' => $entitlements->limit('channels'),
                'used' => $entitlements->channelCount(),
                'can_add' => $entitlements->canAddChannel(),
            ],
            'meta' => [
                'configured' => MetaGraph::isConfigured(),
                'app_id' => config('services.meta.app_id'),
                'whatsapp_config_id' => config('services.meta.whatsapp_config_id'),
                'graph_version' => MetaGraph::version(),
            ],
            'telegramAvailable' => $merchant->hasFeature('telegram'),
            'webhookUrls' => [
                'meta' => route('webhooks.meta'),
            ],
        ]);
    }

    // ── Facebook / Instagram (OAuth) ───────────────────────────────────

    public function redirectToMeta(Request $request): RedirectResponse
    {
        if (! MetaGraph::isConfigured()) {
            return redirect()->route('channels.index')->with('error', 'Meta channels are not configured on this server.');
        }

        $state = Str::random(40);
        $request->session()->put('meta_oauth_state', $state);

        $query = http_build_query([
            'client_id' => config('services.meta.app_id'),
            'redirect_uri' => route('oauth.meta.callback'),
            'scope' => 'pages_show_list,pages_messaging,pages_manage_metadata,pages_read_engagement,business_management,instagram_basic,instagram_manage_messages',
            'state' => $state,
            'response_type' => 'code',
        ]);

        return redirect()->away(MetaGraph::dialogUrl().'?'.$query);
    }

    public function handleMetaCallback(Request $request): RedirectResponse|Response
    {
        $stored = $request->session()->pull('meta_oauth_state', '');
        if (! $stored || ! hash_equals($stored, (string) $request->query('state', ''))) {
            return redirect()->route('channels.index')->with('error', 'The connection link expired. Please try again.');
        }

        if ($request->has('error') || ! $request->filled('code')) {
            return redirect()->route('channels.index')->with('error', 'Facebook authorization was cancelled.');
        }

        try {
            $pages = $this->connector->metaPagesFromCode((string) $request->query('code'), route('oauth.meta.callback'));
        } catch (ChannelConnectionException $e) {
            return redirect()->route('channels.index')->with('error', $e->getMessage());
        }

        if ($pages === []) {
            return redirect()->route('channels.index')->with('error', 'No Facebook Pages were shared with Nexus. Make sure you select at least one Page.');
        }

        if (count($pages) === 1) {
            return $this->finishPage($request, $pages[0]);
        }

        // Page tokens stay in the server-side session; the browser only gets names.
        $request->session()->put('meta_oauth_pages', encrypt($pages));

        return Inertia::render('Settings/SelectPage', [
            'pages' => collect($pages)->map(fn ($p) => [
                'id' => $p['id'],
                'name' => $p['name'],
                'instagram_username' => $p['instagram']['username'] ?? null,
                'has_instagram' => $p['instagram'] !== null,
            ])->all(),
        ]);
    }

    public function selectPage(Request $request): RedirectResponse
    {
        $validated = $request->validate(['page_id' => 'required|string|max:64']);
        $encrypted = $request->session()->pull('meta_oauth_pages');
        $pages = $encrypted ? decrypt($encrypted) : [];
        $page = collect($pages)->firstWhere('id', $validated['page_id']);

        if (! $page) {
            return redirect()->route('channels.index')->with('error', 'That Page is no longer available. Please connect again.');
        }

        return $this->finishPage($request, $page);
    }

    private function finishPage(Request $request, array $page): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        try {
            $result = $this->connector->connectPage($merchant, $page);
        } catch (ChannelConnectionException $e) {
            return redirect()->route('channels.index')->with('error', $e->getMessage());
        }

        $names = collect($result['connected'])->pluck('label')->implode(' and ');
        ActivityLog::record($merchant->id, 'channel.connected', "Connected {$names}.");

        $redirect = redirect()->route('channels.index')->with('success', "Connected {$names}.");

        return $result['skipped'] ? $redirect->with('info', implode(' ', $result['skipped'])) : $redirect;
    }

    // ── WhatsApp ───────────────────────────────────────────────────────

    public function whatsappEmbeddedSignup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:2048',
            'waba_id' => 'nullable|string|max:64|regex:/^\d+$/',
            'phone_number_id' => 'nullable|string|max:64|regex:/^\d+$/',
        ]);

        $merchant = $request->user()->merchant;

        try {
            $channel = $this->connector->connectWhatsAppEmbedded($merchant, $validated['code'], $validated['waba_id'] ?? null, $validated['phone_number_id'] ?? null);
        } catch (ChannelConnectionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        ActivityLog::record($merchant->id, 'channel.connected', "Connected WhatsApp {$channel->label}.");

        return response()->json(['channel' => $channel->toPublicArray()]);
    }

    public function whatsappManual(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'phone_number_id' => 'required|string|max:64|regex:/^\d+$/',
            'waba_id' => 'required|string|max:64|regex:/^\d+$/',
            'access_token' => 'required|string|min:20|max:1024',
        ]);

        $merchant = $request->user()->merchant;

        try {
            $channel = $this->connector->connectWhatsAppManual($merchant, $validated['phone_number_id'], $validated['access_token'], $validated['waba_id']);
        } catch (ChannelConnectionException $e) {
            return back()->withErrors(['access_token' => $e->getMessage()]);
        }

        ActivityLog::record($merchant->id, 'channel.connected', "Connected WhatsApp {$channel->label}.");

        return back()->with('success', "WhatsApp {$channel->label} connected.");
    }

    // ── Telegram ───────────────────────────────────────────────────────

    public function telegram(Request $request): RedirectResponse
    {
        $validated = $request->validate(['bot_token' => 'required|string|max:100']);
        $merchant = $request->user()->merchant;

        try {
            $channel = $this->connector->connectTelegram($merchant, $validated['bot_token']);
        } catch (ChannelConnectionException $e) {
            return back()->withErrors(['bot_token' => $e->getMessage()]);
        }

        ActivityLog::record($merchant->id, 'channel.connected', "Connected Telegram bot {$channel->label}.");

        return back()->with($channel->status === 'connected' ? 'success' : 'info', $channel->status === 'connected'
            ? "Telegram bot {$channel->label} connected."
            : $channel->last_error);
    }

    // ── Website chat ───────────────────────────────────────────────────

    public function enableWebChat(Request $request): RedirectResponse
    {
        $this->connector->enableWebChat($request->user()->merchant);

        return back()->with('success', 'Website chat is on. Add the snippet to your website.');
    }

    public function updateWebChat(Request $request, Channel $channel): RedirectResponse
    {
        abort_unless($channel->platform === 'webchat' && $channel->belongsToMerchant($request->user()->merchant), 404);

        $validated = $request->validate([
            'title' => 'required|string|max:60',
            'greeting' => 'nullable|string|max:300',
            'accent_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'position' => 'required|in:left,right',
            'collect_phone' => 'boolean',
            'allowed_origins' => 'array|max:10',
            'allowed_origins.*' => ['string', 'max:200', 'regex:/^https?:\/\/[a-z0-9.-]+(:\d+)?$/i'],
            'is_active' => 'boolean',
        ]);

        $channel->forceFill([
            'is_active' => $validated['is_active'] ?? $channel->is_active,
            'status' => ($validated['is_active'] ?? $channel->is_active) ? 'connected' : 'disconnected',
            'settings' => array_merge($channel->settings ?? [], [
                'title' => $validated['title'],
                'greeting' => $validated['greeting'] ?? '',
                'accent_color' => strtolower($validated['accent_color']),
                'position' => $validated['position'],
                'collect_phone' => (bool) ($validated['collect_phone'] ?? false),
                'allowed_origins' => array_values(array_unique(array_map(fn ($o) => rtrim(strtolower($o), '/'), $validated['allowed_origins'] ?? []))),
            ]),
        ])->save();

        return back()->with('success', 'Website chat settings saved.');
    }

    public function testWebChat(Request $request): View
    {
        $merchant = $request->user()->merchant;
        $channel = $merchant->channels()->where('platform', 'webchat')->where('is_active', true)->firstOrFail();

        return view('widget.test', ['key' => $channel->webhook_key, 'businessName' => $merchant->business_name]);
    }

    // ── Disconnect ─────────────────────────────────────────────────────

    public function destroy(Request $request, Channel $channel): RedirectResponse
    {
        abort_unless($channel->belongsToMerchant($request->user()->merchant), 404);

        $this->connector->disconnect($channel);
        ActivityLog::record($channel->merchant_id, 'channel.disconnected', "Disconnected {$channel->label}.");

        return back()->with('success', "{$channel->label} disconnected.");
    }
}
