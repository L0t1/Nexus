<?php

namespace App\Http\Controllers;

use App\Services\SalesMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        if (! $merchant || ! $merchant->onboarding_completed) {
            return Inertia::render('Onboarding');
        }

        // Single aggregated query replaces 11 separate DB round-trips.
        // Cached for 60 seconds per merchant to protect under rapid refreshes.
        // Cached briefly per merchant to absorb rapid refreshes. "Today" and
        // "this month" are the merchant's, and revenue counts only confirmed,
        // not cancelled or returned, orders.
        $stats = Cache::remember("dashboard:stats:{$merchant->id}", 60, function () use ($merchant) {
            $metrics = new SalesMetrics($merchant);
            $today = $metrics->totals($metrics->now()->startOfDay());
            $month = $metrics->totals($metrics->now()->startOfMonth());

            $orderStats = $merchant->orders()
                ->selectRaw("
                    COUNT(*) as total_orders,
                    SUM(CASE WHEN fulfillment_status IN ('draft','confirmed') THEN 1 ELSE 0 END) as pending_orders,
                    SUM(CASE WHEN fulfillment_status IN ('dispatched','in_transit','out_for_delivery') THEN 1 ELSE 0 END) as in_transit,
                    SUM(CASE WHEN fulfillment_status = 'delivered' THEN 1 ELSE 0 END) as delivered
                ")
                ->toBase()->first();

            $convStats = $merchant->conversations()
                ->selectRaw("
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_conversations,
                    SUM(CASE WHEN is_unread = true THEN 1 ELSE 0 END) as unread_conversations
                ")
                ->toBase()->first();

            return [
                'total_orders' => (int) $orderStats->total_orders,
                'orders_today' => $today['orders'],
                'pending_orders' => (int) $orderStats->pending_orders,
                'in_transit' => (int) $orderStats->in_transit,
                'delivered' => (int) $orderStats->delivered,
                'revenue_today' => $today['revenue'],
                'revenue_month' => $month['revenue'],
                'active_conversations' => (int) $convStats->active_conversations,
                'unread_conversations' => (int) $convStats->unread_conversations,
                'total_contacts' => $merchant->contacts()->count(),
                // Cash couriers have collected and not yet paid to the merchant.
                'cod_pending' => $merchant->orders()->codPending()->count(),
                'cod_amount' => round((float) $merchant->orders()->codPending()->sum('total'), 2),
            ];
        });

        $recentOrders = $merchant->orders()
            ->with('contact:id,name,phone')
            ->latest()
            ->take(10)
            ->get();

        $recentConversations = $merchant->conversations()
            ->with('contact:id,name,platform')
            ->latest('last_message_at')
            ->take(5)
            ->get();

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'recentOrders' => $recentOrders,
            'activeChats' => $recentConversations,
        ]);
    }
}
