<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\Order;
use App\Models\Scopes\MerchantScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One definition of the sales numbers, shared by the dashboard and
 * analytics.
 *
 * - A sale is an order that was confirmed and not cancelled or returned
 *   (Order::scopeCountable), dated by when it was confirmed, so drafts and
 *   cancelled orders never count as revenue.
 * - Days and months are the merchant's own, in their time zone.
 */
class SalesMetrics
{
    private readonly string $tz;

    public function __construct(private readonly Merchant $merchant)
    {
        $this->tz = $merchant->timezone();
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->tz);
    }

    /** Start of the day `$days - 1` days ago, so "7 days" means today and the six before it. */
    public function periodStart(int $days): CarbonImmutable
    {
        return $this->now()->startOfDay()->subDays(max(1, $days) - 1);
    }

    /**
     * Countable orders confirmed in [from, to).
     *
     * @return Builder<Order>
     */
    public function sales(CarbonImmutable $from, ?CarbonImmutable $to = null): Builder
    {
        return Order::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $this->merchant->id)
            ->countable()
            ->where('confirmed_at', '>=', $from->utc())
            ->when($to, fn ($q) => $q->where('confirmed_at', '<', $to->utc()));
    }

    /**
     * Money and customers for the period starting at `$from`:
     * - cod_collected: cash couriers paid to the shop, by settlement date;
     * - delivery_expenses: courier fees on orders confirmed in the period
     *   (returned orders included: the courier is paid either way);
     * - customers: distinct customers (by phone) with a sale in the period;
     * - returning_customers: those of them with an earlier sale;
     * - retention_rate: returning ÷ customers, as a percentage.
     *
     * @return array{cod_collected: float, delivery_expenses: float, customers: int, returning_customers: int, retention_rate: float}
     */
    public function moneyAndCustomers(CarbonImmutable $from): array
    {
        $merchantId = $this->merchant->id;

        $collected = (float) DB::table('courier_settlements')->where('merchant_id', $merchantId)
            ->where('settled_on', '>=', $from->format('Y-m-d'))->sum('received_amount');

        $expenses = (float) Order::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->whereNotIn('fulfillment_status', ['draft', 'cancelled'])
            ->where('confirmed_at', '>=', $from->utc())->sum('courier_fee');

        $phones = $this->sales($from)->whereNotNull('customer_phone')->distinct();
        $customers = (clone $phones)->count('customer_phone');
        $returning = (clone $phones)->whereExists(fn ($q) => $q->select(DB::raw(1))->from('orders as earlier')
            ->whereColumn('earlier.merchant_id', 'orders.merchant_id')
            ->whereColumn('earlier.customer_phone', 'orders.customer_phone')
            ->whereIn('earlier.fulfillment_status', ['confirmed', 'dispatched', 'in_transit', 'out_for_delivery', 'delivered'])
            ->whereNull('earlier.deleted_at')
            ->where('earlier.confirmed_at', '<', $from->utc()))
            ->count('customer_phone');

        return [
            'cod_collected' => round($collected, 2),
            'delivery_expenses' => round($expenses, 2),
            'customers' => $customers,
            'returning_customers' => $returning,
            'retention_rate' => $customers ? round($returning / $customers * 100, 1) : 0.0,
        ];
    }

    /** @return array{orders: int, revenue: float} */
    public function totals(CarbonImmutable $from, ?CarbonImmutable $to = null): array
    {
        $row = $this->sales($from, $to)->selectRaw('COUNT(*) as orders, COALESCE(SUM(total), 0) as revenue')->toBase()->first();

        return ['orders' => (int) $row->orders, 'revenue' => round((float) $row->revenue, 2)];
    }

    /**
     * Revenue and order count per merchant-local day. Grouped in PHP so the
     * time zone is right on every database.
     *
     * @return list<array{date: string, label: string, revenue: float, orders: int}>
     */
    public function daily(int $days): array
    {
        $start = $this->periodStart($days);
        $buckets = [];
        for ($d = $start; $d <= $this->now(); $d = $d->addDay()) {
            $buckets[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('M d'), 'revenue' => 0.0, 'orders' => 0];
        }

        $this->sales($start)->select(['id', 'confirmed_at', 'total'])->orderBy('id')->lazyById(1000)->each(function (Order $o) use (&$buckets) {
            $key = $o->confirmed_at->copy()->timezone($this->tz)->format('Y-m-d');
            if (isset($buckets[$key])) {
                $buckets[$key]['revenue'] = round($buckets[$key]['revenue'] + (float) $o->total, 2);
                $buckets[$key]['orders']++;
            }
        });

        return array_values($buckets);
    }

    /**
     * Delivery outcomes of orders that reached one in the period: delivered
     * (and not since returned) versus returned.
     *
     * @return array{delivered: int, returned: int, return_rate: float}
     */
    public function outcomes(CarbonImmutable $from): array
    {
        $base = Order::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $this->merchant->id);
        $delivered = (clone $base)->where('fulfillment_status', 'delivered')->where('delivered_at', '>=', $from->utc())->count();
        $returned = (clone $base)->where('fulfillment_status', 'returned')->where('returned_at', '>=', $from->utc())->count();
        $finished = $delivered + $returned;

        return ['delivered' => $delivered, 'returned' => $returned, 'return_rate' => $finished ? round($returned / $finished * 100, 1) : 0.0];
    }

    /** @return list<array{name: string, sold: int, revenue: float}> */
    public function topProducts(CarbonImmutable $from, int $limit = 5): array
    {
        $orderIds = $this->sales($from)->select('id');

        return DB::table('order_items')
            ->whereIn('order_id', $orderIds)
            ->selectRaw('COALESCE(product_id, 0) as pid, MAX(name) as name, SUM(quantity) as sold, SUM(line_total) as revenue')
            ->groupByRaw('COALESCE(product_id, 0), CASE WHEN product_id IS NULL THEN name ELSE \'\' END')
            ->orderByDesc('sold')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'sold' => (int) $r->sold, 'revenue' => round((float) $r->revenue, 2)])
            ->all();
    }
}
