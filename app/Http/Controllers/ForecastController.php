<?php

namespace App\Http\Controllers;

use App\Models\DemandForecast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class ForecastController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        // Generate/refresh forecasts
        $this->generateForecasts($merchant);

        $forecasts = DemandForecast::where('merchant_id', $merchant->id)
            ->where('forecast_date', '>=', now($merchant->timezone())->format('Y-m-d 00:00:00'))
            ->orderBy('forecast_date')
            ->orderByDesc('predicted_demand')
            ->get()
            ->groupBy('product_name');

        // Historical sales data (last 30 days per product)
        $cacheKey = "merchant:{$merchant->id}:sales_history";
        $salesHistory = Cache::remember($cacheKey, 3600, function () use ($merchant) {
            $orders = $merchant->orders()
                ->where('confirmed_at', '>=', now()->subDays(90))
                ->countable() // confirmed, in delivery or delivered; not cancelled or returned
                ->select('items', 'confirmed_at')
                ->get();

            $daily = [];
            foreach ($orders as $order) {
                $date = $order->confirmed_at->timezone($merchant->timezone())->format('Y-m-d');
                foreach ($order->items ?? [] as $item) {
                    $name = $item['name'] ?? 'Unknown';
                    $daily[$name][$date] = ($daily[$name][$date] ?? 0) + ($item['qty'] ?? 1);
                }
            }

            return $daily;
        });

        // Low stock alerts
        // Low stock: what is left to sell (on hand minus reserved for confirmed orders).
        $lowStockProducts = $merchant->products()
            ->where('is_active', true)
            ->where('track_stock', true)
            ->whereRaw('stock - reserved <= 10')
            ->orderByRaw('stock - reserved')
            ->get(['id', 'name', 'stock', 'reserved', 'sku'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'stock' => $p->available]);
        $productsByName = $merchant->products()->get(['id', 'name', 'stock', 'reserved'])->keyBy('name');
        $weekEnd = now($merchant->timezone())->startOfDay()->addDays(7);

        // Restock recommendations
        $restockRecommendations = [];
        foreach ($forecasts as $productName => $productForecasts) {
            $next7Days = $productForecasts->filter(fn ($f) => $f->forecast_date->lt($weekEnd));
            $totalDemand = $next7Days->sum('predicted_demand');
            $product = $productsByName->get($productName);
            $currentStock = $product ? $product->available : 0;

            if ($totalDemand > $currentStock) {
                $restockRecommendations[] = [
                    'product' => $productName,
                    'current_stock' => $currentStock,
                    'predicted_7d' => $totalDemand,
                    'shortfall' => $totalDemand - $currentStock,
                    'trend' => $next7Days->first()->trend ?? 'stable',
                ];
            }
        }

        return Inertia::render('Forecast/Index', [
            'forecasts' => $forecasts,
            'salesHistory' => $salesHistory,
            'lowStockProducts' => $lowStockProducts,
            'restockRecommendations' => $restockRecommendations,
        ]);
    }

    /**
     * Simple linear regression-based demand forecasting.
     * Uses the last 30 days of sales data to predict next 14 days.
     */
    private function generateForecasts($merchant): void
    {
        $cacheKey = "merchant:{$merchant->id}:forecasts_generated";
        if (Cache::has($cacheKey)) {
            return;
        } // Already generated today

        // Get sales data for last 60 days
        $tz = $merchant->timezone();
        $orders = $merchant->orders()
            ->where('confirmed_at', '>=', now()->subDays(60))
            ->countable() // confirmed, in delivery or delivered; not cancelled or returned
            ->select('items', 'confirmed_at')
            ->get();
        $productIds = $merchant->products()->pluck('id', 'name');

        $rows = [];
        $productDailySales = [];
        foreach ($orders as $order) {
            $date = $order->confirmed_at->timezone($tz)->format('Y-m-d');
            foreach ($order->items ?? [] as $item) {
                $name = $item['name'] ?? 'Unknown';
                $productDailySales[$name][$date] = ($productDailySales[$name][$date] ?? 0) + ($item['qty'] ?? 1);
            }
        }

        foreach ($productDailySales as $productName => $dailySales) {
            // Fill missing days with 0
            $sales = [];
            for ($i = 59; $i >= 0; $i--) {
                $date = now($tz)->subDays($i)->format('Y-m-d');
                $sales[] = $dailySales[$date] ?? 0;
            }

            // Simple moving average (7-day window)
            $recentAvg = count($sales) >= 7 ? array_sum(array_slice($sales, -7)) / 7 : (array_sum($sales) / max(count($sales), 1));

            // Trend: compare last 7 days avg vs previous 7 days avg
            $last7 = array_sum(array_slice($sales, -7)) / 7;
            $prev7 = array_sum(array_slice($sales, -14, 7)) / 7;
            $trend = $last7 > $prev7 * 1.1 ? 'rising' : ($last7 < $prev7 * 0.9 ? 'falling' : 'stable');

            // Generate 14-day forecast
            for ($d = 0; $d < 14; $d++) {
                $day = now($tz)->startOfDay()->addDays($d);
                $forecastDate = $day->format('Y-m-d 00:00:00');
                $dayOfWeek = $day->dayOfWeek;

                // Weekend adjustment (usually lower)
                $weekendFactor = in_array($dayOfWeek, [0, 6]) ? 0.7 : 1.0;
                $trendFactor = $trend === 'rising' ? 1 + ($d * 0.02) : ($trend === 'falling' ? 1 - ($d * 0.01) : 1.0);

                $predicted = max(0, round($recentAvg * $weekendFactor * $trendFactor));
                $confidence = max(30, min(95, 85 - ($d * 3))); // Confidence decreases with distance

                $rows[] = [
                    'merchant_id' => $merchant->id,
                    'product_name' => $productName,
                    'forecast_date' => $forecastDate,
                    'product_id' => $productIds[$productName] ?? null,
                    'predicted_demand' => $predicted,
                    'confidence' => $confidence,
                    'trend' => $trend,
                    'factors' => json_encode(['method' => 'moving_average_7d', 'weekend_adjusted' => in_array($dayOfWeek, [0, 6])]),
                ];
            }
        }

        // One statement per 500 rows instead of two queries per product and day.
        foreach (array_chunk($rows, 500) as $chunk) {
            DemandForecast::upsert($chunk, ['merchant_id', 'product_name', 'forecast_date'], ['product_id', 'predicted_demand', 'confidence', 'trend', 'factors', 'updated_at']);
        }

        Cache::put($cacheKey, true, now()->endOfDay());
    }
}
