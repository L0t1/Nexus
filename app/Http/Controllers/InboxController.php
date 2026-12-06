<?php

namespace App\Http\Controllers;

use App\Ai\OpenAiClient;
use App\Channels\ChannelApiException;
use App\Channels\ChannelRegistry;
use App\Models\ActivityLog;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Message;
use App\Models\User;
use App\Services\AiChatService;
use App\Services\OutboundMessageService;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class InboxController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $hasPriorityInbox = $merchant->hasFeature('priority_inbox');
        $hasTags = $merchant->hasFeature('tags');

        $query = $merchant->conversations()
            ->with(['contact:id,name,phone,platform,city', 'contact.tags:id,name,color', 'assignee:id,name'])
            ->when($request->input('status'), fn ($q, $status) => $status === 'closed'
                ? $q->whereIn('status', ['resolved', 'archived'])
                : $q->where('status', $status))
            ->when($request->input('assigned'), fn ($q, $assigned) => match ($assigned) {
                'me' => $q->where('assigned_to', $request->user()->id),
                'unassigned' => $q->whereNull('assigned_to'),
                default => $q,
            })
            ->when($request->input('platform'), fn ($q, $platform) => $q->forPlatform($platform))
            ->when($hasTags && $request->integer('tag'), fn ($q) => $q->whereHas('contact.tags', fn ($t) => $t->whereKey($request->integer('tag'))))
            ->when(trim((string) $request->input('search')), fn ($q, $search) => $q->whereHas('contact', fn ($c) => Search::apply($c, ['name', 'phone'], $search)));

        if ($hasPriorityInbox) {
            $query->withCount(['orders' => fn ($q) => $q->where('fulfillment_status', 'delivered')])
                ->orderByDesc('orders_count')
                ->orderByDesc('last_message_at');
        } else {
            $query->latest('last_message_at');
        }

        $conversations = $query->paginate(30);

        return Inertia::render('Inbox/Index', [
            'conversations' => $conversations,
            'filters' => $request->only(['status', 'platform', 'search', 'assigned', 'tag']),
            'tags' => $hasTags ? $merchant->tags()->orderBy('name')->get(['id', 'name', 'color']) : [],
        ]);
    }

    public function show(Request $request, Conversation $conversation): Response
    {
        // Simple ownership check instead of policy
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 403);

        $conversation->load('contact.tags:id,name,color');
        $conversation->markAsRead();

        $messages = $conversation->messages()
            ->with('sender:id,name')
            ->latest()
            ->paginate(50);

        $merchant = $request->user()->merchant;

        // Closures are skipped on the page's partial reloads (polling).
        return Inertia::render('Inbox/Show', [
            'conversation' => $conversation,
            'replyWindow' => fn () => $conversation->replyWindow(),
            'messages' => $messages,
            'orders' => fn () => $conversation->orders()->latest()->get(),
            'products' => fn () => OrderController::catalogFor($merchant),
            'couponsEnabled' => fn () => $merchant->hasFeature('coupons'),
            'templates' => fn () => $merchant->replyTemplates()
                ->orderByDesc('usage_count')
                ->get(['id', 'shortcut', 'name', 'body', 'category']),
            'scheduledMessages' => fn () => $merchant->scheduledMessages()
                ->where('conversation_id', $conversation->id)
                ->where('status', 'pending')
                ->orderBy('scheduled_at')
                ->get(),
            'notes' => fn () => $conversation->notes()->with('author:id,name')->latest()->limit(100)->get(),
            'team' => fn () => $merchant->team()->orderBy('name')->get(['id', 'name']),
            'tags' => fn () => $merchant->hasFeature('tags') ? $merchant->tags()->orderBy('name')->get(['id', 'name', 'color']) : [],
        ]);
    }

    /**
     * Draft a reply with AI for the agent to edit and send themselves. Nothing
     * reaches the customer from here.
     */
    public function suggestReply(Request $request, Conversation $conversation, AiChatService $ai): JsonResponse
    {
        $merchant = $request->user()->merchant;
        abort_unless($conversation->belongsToMerchant($merchant), 404);

        if (! OpenAiClient::configured()) {
            return response()->json(['message' => 'AI is not set up on this server.'], 422);
        }
        if (! $merchant->entitlements()->hasAiCredits()) {
            return response()->json(['message' => 'No AI credits left this month.'], 422);
        }

        $inbound = $conversation->messages()->where('direction', 'inbound')->whereNotNull('body')->latest('id')->first();
        if (! $inbound) {
            return response()->json(['message' => 'There is no customer message to answer yet.'], 422);
        }

        $draft = $ai->generateReply($inbound, $conversation, 'suggestion');
        if ($draft === null) {
            return response()->json(['message' => 'The AI could not write a usable draft. Try again or write the reply yourself.'], 422);
        }

        $merchant->consumeAiCredits(1);

        return response()->json(['draft' => $draft]);
    }

    /** Assign the conversation to a team member, or clear the assignment. */
    public function assign(Request $request, Conversation $conversation): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        abort_unless($conversation->belongsToMerchant($merchant), 404);

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', Rule::in($merchant->team()->pluck('id')->all())],
        ]);
        $assignee = isset($validated['user_id']) ? User::find($validated['user_id']) : null;

        $conversation->update(['assigned_to' => $assignee?->id]);

        ActivityLog::record($merchant->id, 'conversation.assigned', $assignee
            ? "Assigned the conversation with {$conversation->contact?->name} to {$assignee->name}."
            : "Unassigned the conversation with {$conversation->contact?->name}.", 'Conversation', $conversation->id, ['assignee' => $assignee?->name]);

        return back();
    }

    public function updateStatus(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 404);

        $validated = $request->validate(['status' => 'required|in:active,pending,resolved,archived']);
        $conversation->update(['status' => $validated['status']]);

        return back();
    }

    public function storeNote(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 404);

        $validated = $request->validate(['body' => 'required|string|max:2000']);
        $conversation->notes()->create([
            'merchant_id' => $conversation->merchant_id,
            'user_id' => $request->user()->id,
            'body' => trim($validated['body']),
        ]);

        return back();
    }

    /** Authors remove their own notes; admins can remove any. */
    public function destroyNote(Request $request, ConversationNote $note): RedirectResponse
    {
        $user = $request->user();
        abort_unless((int) $note->merchant_id === (int) $user->merchant?->id, 404);
        abort_unless((int) $note->user_id === (int) $user->id || $user->hasRole('admin'), 403);

        $note->delete();

        return back();
    }

    public function reply(Request $request, Conversation $conversation, OutboundMessageService $outbound): RedirectResponse
    {
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 403);

        $validated = $request->validate([
            'body' => 'nullable|string|max:4000',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ]);

        $type = 'text';
        $media = null;

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('chat-images', 'public');
            $type = 'image';
            // Providers fetch the image from this public URL.
            $media = ['url' => asset('storage/'.$path), 'path' => $path];
        }

        if (blank($validated['body'] ?? null) && ! $media) {
            return back()->withErrors(['body' => 'Write a message or attach an image.']);
        }

        $outbound->send($conversation, $validated['body'] ?? null, $request->user(), $type, $media);

        ActivityLog::record($conversation->merchant_id, 'message.sent', "Sent message to {$conversation->contact?->name}.", 'Conversation', $conversation->id, ['customer' => $conversation->contact?->name]);

        return back();
    }

    public function retry(Request $request, Message $message, OutboundMessageService $outbound): RedirectResponse
    {
        $conversation = $message->conversation;
        abort_unless($conversation && $conversation->belongsToMerchant($request->user()->merchant), 404);

        return $outbound->retry($message)
            ? back()->with('success', 'Message queued again.')
            : back()->with('error', 'This message cannot be sent again: it has not failed, or the conversation has no connected channel.');
    }

    /**
     * Inbound media from providers that require the channel token to
     * download (WhatsApp, Telegram) is streamed through Nexus.
     */
    public function media(Request $request, Message $message, ChannelRegistry $registry): SymfonyResponse
    {
        $conversation = $message->conversation;
        abort_unless($conversation && $conversation->belongsToMerchant($request->user()->merchant), 404);

        $channel = $message->channel_id ? Channel::find($message->channel_id) : null;
        abort_unless($channel && is_array($message->media), 404);

        try {
            $response = $registry->for($channel->platform)?->media($channel, $message->media);
        } catch (ChannelApiException) {
            abort(502, 'The provider did not return this file. It may have expired.');
        }

        abort_if($response === null, 404);

        return $response;
    }

    public function destroy(Request $request, Conversation $conversation): RedirectResponse
    {
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 403);

        ActivityLog::record($conversation->merchant_id, 'conversation.deleted', "Deleted conversation with {$conversation->contact->name}.", 'Conversation', $conversation->id, ['customer' => $conversation->contact->name]);

        $conversation->messages()->delete();
        $conversation->delete();

        return redirect()->route('inbox.index')->with('success', 'Conversation deleted.');
    }
}
