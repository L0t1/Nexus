<?php

namespace App\Http\Controllers;

use App\Services\SalesMetrics;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sales analytics in the merchant's time zone. Revenue and order counts come
 * from confirmed, not cancelled or returned, orders (see SalesMetrics).
 */
class AnalyticsController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;
        $days = (int) $request->input('days', 30);
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;

        $metrics = new SalesMetrics($merchant);
        $from = $metrics->periodStart($days);
        $totals = $metrics->totals($from);
        $outcomes = $metrics->outcomes($from);
        $finished = $outcomes['delivered'] + $outcomes['returned'];
        $money = $metrics->moneyAndCustomers($from);

        $placed = $merchant->orders()->where('created_at', '>=', $from->utc());

        return Inertia::render('Analytics/Index', [
            'chartData' => array_map(fn ($d) => ['date' => $d['label'], 'revenue' => $d['revenue'], 'orders' => $d['orders']], $metrics->daily($days)),
            'summary' => [
                'total_revenue' => $totals['revenue'],
                'total_orders' => $totals['orders'],
                'avg_order_value' => $totals['orders'] ? round($totals['revenue'] / $totals['orders'], 2) : 0,
                'delivered_orders' => $outcomes['delivered'],
                'returned_orders' => $outcomes['returned'],
                'finished_orders' => $finished,
                'delivery_rate' => $finished ? round($outcomes['delivered'] / $finished * 100, 1) : 0,
                'return_rate' => $outcomes['return_rate'],
                'cancelled_orders' => (clone $placed)->where('fulfillment_status', 'cancelled')->count(),
                ...$money,
                // Cash couriers hold now, whatever the period.
                'cod_pending' => round((float) $merchant->orders()->codPending()->sum('total'), 2),
            ],
            // Every order created in the period, by where it is now.
            'statusBreakdown' => (clone $placed)->selectRaw('fulfillment_status, COUNT(*) as count')
                ->groupBy('fulfillment_status')->pluck('count', 'fulfillment_status')->map(fn ($v) => (int) $v),
            'sourceBreakdown' => $metrics->sales($from)->selectRaw('source, COUNT(*) as count')
                ->groupBy('source')->pluck('count', 'source')->map(fn ($v) => (int) $v),
            'topCities' => $metrics->sales($from)->whereNotNull('shipping_city')
                ->selectRaw('shipping_city, COUNT(*) as orders, SUM(total) as revenue')
                ->groupBy('shipping_city')->orderByDesc('orders')->limit(10)->toBase()->get()
                ->map(fn ($r) => ['city' => $r->shipping_city, 'orders' => (int) $r->orders, 'revenue' => round((float) $r->revenue, 2)]),
            'channelBreakdown' => $merchant->conversations()->where('created_at', '>=', $from->utc())
                ->selectRaw('platform, COUNT(*) as count')->groupBy('platform')->pluck('count', 'platform')->map(fn ($v) => (int) $v),
            'topProducts' => $metrics->topProducts($from),
            'days' => $days,
            'timezone' => $merchant->timezone(),
        ]);
    }
}
