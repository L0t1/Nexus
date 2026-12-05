<?php

namespace App\Http\Controllers;

use App\Channels\ChannelApiException;
use App\Channels\ChannelRegistry;
use App\Models\ActivityLog;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\OutboundMessageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class InboxController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $hasPriorityInbox = $merchant->hasFeature('priority_inbox');

        $query = $merchant->conversations()
            ->with(['contact:id,name,phone,platform,city', 'assignee:id,name'])
            ->when($request->input('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->input('platform'), fn ($q, $platform) => $q->forPlatform($platform))
            ->when($request->input('search'), function ($q, $search) {
                $q->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"));
            });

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
            'filters' => $request->only(['status', 'platform', 'search']),
        ]);
    }

    public function show(Request $request, Conversation $conversation): Response
    {
        // Simple ownership check instead of policy
        abort_unless($conversation->belongsToMerchant($request->user()->merchant), 403);

        $conversation->load('contact');
        $conversation->markAsRead();

        $messages = $conversation->messages()
            ->with('sender:id,name')
            ->latest()
            ->paginate(50);

        $orders = $conversation->orders()
            ->latest()
            ->get();

        // Pass available products so the order form can offer product selection
        $products = $request->user()->merchant->products()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'stock', 'sku']);

        // Quick reply templates
        $templates = $request->user()->merchant->replyTemplates()
            ->orderByDesc('usage_count')
            ->get(['id', 'shortcut', 'name', 'body', 'category']);

        // Pending scheduled messages for this conversation
        $scheduledMessages = $request->user()->merchant->scheduledMessages()
            ->where('conversation_id', $conversation->id)
            ->where('status', 'pending')
            ->orderBy('scheduled_at')
            ->get();

        return Inertia::render('Inbox/Show', [
            'conversation' => $conversation,
            'messages' => $messages,
            'orders' => $orders,
            'products' => $products,
            'templates' => $templates,
            'scheduledMessages' => $scheduledMessages,
        ]);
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
            : back()->with('error', 'Only failed messages can be retried.');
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

        abort_unless($response, 404);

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
