<?php

namespace App\Http\Controllers\Api;

use App\Channels\InboundMessage;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Public API for the website-chat widget. The channel was resolved and the
 * origin checked by WidgetCors. A visitor is identified by a random token
 * the widget keeps in localStorage; only a hash of it is stored.
 */
class WidgetController extends Controller
{
    public function config(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $merchant = $channel->merchant()->withoutGlobalScopes()->first();

        return response()->json([
            'title' => $channel->setting('title') ?: $merchant?->business_name,
            'greeting' => $channel->setting('greeting'),
            'accent_color' => $channel->setting('accent_color', '#6366f1'),
            'position' => $channel->setting('position', 'right'),
            'collect_phone' => (bool) $channel->setting('collect_phone', true),
            'business_name' => $merchant?->business_name,
        ]);
    }

    public function session(Request $request): JsonResponse
    {
        $this->channel($request);

        return response()->json(['visitor_token' => Str::random(48)]);
    }

    public function messages(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $conversation = $this->conversation($channel, $request);

        if (! $conversation) {
            return response()->json(['messages' => []]);
        }

        $after = (int) $request->query('after', 0);

        $messages = Message::where('conversation_id', $conversation->id)
            ->where('id', '>', $after)
            ->whereIn('type', ['text', 'image'])
            ->whereNotIn('status', ['failed', 'logged'])
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'direction', 'type', 'body', 'media', 'created_at']);

        return response()->json([
            'messages' => $messages->map(fn (Message $m) => [
                'id' => $m->id,
                'from' => $m->direction === 'inbound' ? 'visitor' : 'business',
                'type' => $m->type,
                'body' => $m->body,
                // Only images Nexus stored itself are public; provider media is never exposed.
                'image_url' => $m->type === 'image' && str_starts_with((string) ($m->media['url'] ?? ''), asset('storage/')) ? $m->media['url'] : null,
                'at' => $m->created_at?->toISOString(),
            ])->values(),
        ]);
    }

    public function send(Request $request, ConversationService $conversations): JsonResponse
    {
        $channel = $this->channel($request);
        $token = $this->visitorToken($request);

        $validated = $request->validate([
            'body' => 'required|string|max:2000',
            'client_id' => 'required|string|max:64|regex:/^[A-Za-z0-9_-]+$/',
            'name' => 'nullable|string|max:100',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
        ]);

        $visitorId = $this->visitorId($token);

        $message = $conversations->ingest(new InboundMessage(
            channel: $channel,
            senderId: $visitorId,
            externalMessageId: $visitorId.':'.$validated['client_id'],
            text: trim($validated['body']),
            senderName: filled($validated['name'] ?? null) ? trim($validated['name']) : null,
            senderPhone: filled($validated['phone'] ?? null) ? preg_replace('/[^\d+]/', '', $validated['phone']) : null,
        ));

        return response()->json(['ok' => true, 'id' => $message?->id], $message ? 201 : 200);
    }

    private function channel(Request $request): Channel
    {
        return $request->attributes->get('webchat_channel');
    }

    private function visitorToken(Request $request): string
    {
        $token = (string) $request->header('X-Visitor-Token', '');
        abort_unless(preg_match('/^[A-Za-z0-9]{32,64}$/', $token) === 1, 401, 'Missing visitor session.');

        return $token;
    }

    private function visitorId(string $token): string
    {
        return 'v_'.substr(hash('sha256', $token), 0, 40);
    }

    private function conversation(Channel $channel, Request $request): ?Conversation
    {
        $visitorId = $this->visitorId($this->visitorToken($request));

        $contactExists = Contact::withoutGlobalScopes()
            ->where('merchant_id', $channel->merchant_id)
            ->where('platform', 'webchat')
            ->where('external_id', $visitorId)
            ->exists();

        if (! $contactExists) {
            return null;
        }

        return Conversation::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->where('external_thread_id', $visitorId)
            ->first();
    }
}
