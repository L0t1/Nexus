<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Audience builder for broadcasts. Sending is deliberately not offered:
 * WhatsApp only delivers marketing outside the 24-hour window as
 * Meta-approved templates to customers who opted in, and Messenger and
 * Instagram forbid promotional messages outside that window. Until template
 * management and opt-in tracking exist, this page shows who a broadcast
 * would reach and how many of them the platforms would let you message now.
 */
class BroadcastController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $filters = $request->validate([
            'city' => 'nullable|string|max:120',
            'gender' => 'nullable|in:male,female',
            'platform' => 'nullable|in:whatsapp,instagram,facebook,telegram,webchat',
            'min_orders' => 'nullable|integer|min:0|max:100000',
        ]);

        $contacts = $merchant->contacts()
            ->when($filters['city'] ?? null, fn ($q, $v) => $q->where('city', $v))
            ->when($filters['gender'] ?? null, fn ($q, $v) => $q->where('gender', $v))
            ->when($filters['platform'] ?? null, fn ($q, $v) => $q->where('platform', $v))
            ->when(($filters['min_orders'] ?? 0) > 0, fn ($q) => $q->where('total_orders', '>=', $filters['min_orders']));

        $byPlatform = (clone $contacts)->selectRaw('platform, count(*) as total')->groupBy('platform')->pluck('total', 'platform');

        // Customers who wrote in the last 24 hours can receive a normal message on every platform.
        $openWindow = Conversation::query()
            ->whereIn('contact_id', (clone $contacts)->select('id'))
            ->where('last_inbound_at', '>=', now()->subDay())
            ->distinct()
            ->count('contact_id');

        return Inertia::render('Broadcasts/Index', [
            'filters' => (object) $filters,
            'cities' => $merchant->contacts()->whereNotNull('city')->distinct()->orderBy('city')->pluck('city'),
            'audience' => [
                'total' => (int) $byPlatform->sum(),
                'by_platform' => $byPlatform,
                'open_window' => $openWindow,
            ],
        ]);
    }
}
