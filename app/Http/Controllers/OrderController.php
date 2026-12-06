<?php

namespace App\Http\Controllers;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\OrderException;
use App\Models\ActivityLog;
use App\Models\Courier;
use App\Models\Merchant;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\Search;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $orders = $merchant->orders()
            ->with('contact:id,name,phone', 'courier:id,name')
            ->when($request->input('status'), fn ($q, $s) => $q->where('fulfillment_status', $s))
            ->when($request->input('payment'), fn ($q, $p) => $q->where('payment_status', $p))
            ->when($request->input('source'), fn ($q, $s) => $q->where('source', $s))
            ->when($request->input('search'), fn ($q, $search) => Search::apply($q, ['order_number', 'customer_name', 'customer_phone', 'tracking_number'], (string) $search))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $rawCounts = $merchant->orders()
            ->selectRaw('fulfillment_status, COUNT(*) as count')
            ->groupBy('fulfillment_status')
            ->pluck('count', 'fulfillment_status');

        $statusCounts = ['all' => (int) $rawCounts->sum()];
        foreach (OrderStatus::values() as $status) {
            $statusCounts[$status] = (int) $rawCounts->get($status, 0);
        }

        return Inertia::render('Orders/Index', [
            'orders' => $orders,
            'statusCounts' => $statusCounts,
            'filters' => $request->only(['status', 'payment', 'source', 'search']),
            'catalog' => self::catalogFor($merchant),
            'couponsEnabled' => $merchant->hasFeature('coupons'),
        ]);
    }

    public function show(Request $request, Order $order): Response
    {
        $merchant = $request->user()->merchant;
        abort_unless($order->belongsToMerchant($merchant), 403);

        $order->load(['contact', 'conversation', 'creator:id,name', 'events.user:id,name', 'invoice', 'orderItems', 'courier', 'settlement:id,reference,settled_on', 'orderForm:id,title']);

        return Inertia::render('Orders/Show', [
            'order' => $order,
            'trackingLink' => $order->trackingLink(),
            'transitions' => array_map(fn (OrderStatus $s) => $s->value, $order->status()->allowedTransitions()),
            'couriers' => $merchant->hasFeature('couriers')
                ? $merchant->couriers()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'fee_per_parcel'])
                : [],
            'catalog' => $order->status() === OrderStatus::Draft ? self::catalogFor($merchant) : [],
            'couponsEnabled' => $merchant->hasFeature('coupons'),
            'possibleDuplicates' => $this->possibleDuplicates($order),
        ]);
    }

    /**
     * Other open orders from the same phone number within three days of this
     * one: a customer who wrote twice, or an order entered twice. Staff decide.
     *
     * @return Collection<int, Order>
     */
    private function possibleDuplicates(Order $order): Collection
    {
        if (blank($order->customer_phone) || ! $order->status()->isOpen()) {
            return collect();
        }

        return Order::where('merchant_id', $order->merchant_id)
            ->whereKeyNot($order->id)
            ->where('customer_phone', $order->customer_phone)
            ->whereIn('fulfillment_status', [OrderStatus::Draft->value, OrderStatus::Confirmed->value])
            ->whereBetween('created_at', [$order->created_at->copy()->subDays(3), $order->created_at->copy()->addDays(3)])
            ->orderBy('created_at')
            ->limit(5)
            ->get(['id', 'order_number', 'fulfillment_status', 'total', 'currency', 'created_at']);
    }

    public function store(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $validated = $request->validate($this->rules($merchant), $this->messages());

        try {
            $order = $this->orders->create(
                $merchant,
                $this->input($validated, $merchant),
                ! empty($validated['conversation_id']) ? OrderSource::Inbox : OrderSource::Manual,
                $request->user(),
                confirm: (bool) ($validated['confirm'] ?? true),
                trustPrices: true,
            );
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        }

        $message = $order->status() === OrderStatus::Draft
            ? "Draft order #{$order->order_number} saved."
            : "Order #{$order->order_number} created.";

        return redirect()->route('orders.show', $order)->with('success', $message);
    }

    /** Edit a draft order (for example one suggested by AI) before confirming it. */
    public function update(Request $request, Order $order): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        abort_unless($order->belongsToMerchant($merchant), 403);

        $validated = $request->validate($this->rules($merchant), $this->messages());

        try {
            $this->orders->updateDraft($order, $this->input($validated, $merchant), $request->user());
            if ($validated['confirm'] ?? false) {
                $this->orders->transition($order, OrderStatus::Confirmed, $request->user());
            }
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        }

        return back()->with('success', ($validated['confirm'] ?? false) ? 'Order confirmed.' : 'Draft saved.');
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->belongsToMerchant($request->user()->merchant), 403);

        $validated = $request->validate([
            'fulfillment_status' => ['nullable', Rule::in(OrderStatus::values())],
            'payment_status' => ['nullable', Rule::in(PaymentStatus::values())],
            'restock' => 'nullable|boolean',
            'reason' => 'nullable|string|max:500',
        ]);

        try {
            if (! empty($validated['fulfillment_status'])) {
                $this->orders->transition($order, OrderStatus::from($validated['fulfillment_status']), $request->user(), [
                    'restock' => $validated['restock'] ?? true,
                    'reason' => $validated['reason'] ?? null,
                ]);
            }
            if (! empty($validated['payment_status'])) {
                $this->orders->setPaymentStatus($order->fresh(), PaymentStatus::from($validated['payment_status']), $request->user());
            }
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()]);
        }

        return back()->with('success', 'Order updated.');
    }

    /** Statuses that make sense for many orders at once. Returns need a restock choice per order. */
    public const BULK_STATUSES = ['confirmed', 'dispatched', 'delivered', 'cancelled'];

    /**
     * Moves several orders through the normal one-by-one transition, each in
     * its own transaction. An order that cannot move (wrong status, no stock,
     * plan limit) is left as it is and reported; the others still move.
     */
    public function bulkStatus(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $validated = $request->validate([
            'order_ids' => 'required|array|min:1|max:100',
            'order_ids.*' => 'integer|distinct',
            'fulfillment_status' => ['required', Rule::in(self::BULK_STATUSES)],
        ]);
        $to = OrderStatus::from($validated['fulfillment_status']);

        $orders = $merchant->orders()->whereIn('id', $validated['order_ids'])->orderBy('id')->get();
        abort_if($orders->count() !== count($validated['order_ids']), 404);

        $moved = 0;
        $skipped = [];
        foreach ($orders as $order) {
            try {
                $this->orders->transition($order, $to, $request->user(), ['reason' => 'Bulk update']);
                $moved++;
            } catch (OrderException $e) {
                $skipped[] = "#{$order->order_number}: {$e->getMessage()}";
            }
        }

        $response = back()->with('success', trans_choice(':count order updated.|:count orders updated.', $moved, ['count' => $moved]));

        return $skipped === [] ? $response : $response->with('error', 'Not changed: '.implode(' ', array_slice($skipped, 0, 5)).(count($skipped) > 5 ? ' (and '.(count($skipped) - 5).' more)' : ''));
    }

    public function dispatch(Request $request, Order $order): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        abort_unless($order->belongsToMerchant($merchant), 403);

        $validated = $request->validate([
            'courier_id' => ['nullable', 'integer', Rule::exists('couriers', 'id')->where('merchant_id', $merchant->id)->whereNull('deleted_at')],
            'tracking_number' => 'nullable|string|max:100',
            'courier_fee' => 'nullable|numeric|min:0|max:100000',
        ]);

        $courier = ! empty($validated['courier_id']) ? Courier::find($validated['courier_id']) : null;

        try {
            $this->orders->dispatch($order, $courier, $validated['tracking_number'] ?? null, $request->user(),
                isset($validated['courier_fee']) ? (float) $validated['courier_fee'] : null);
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()]);
        }

        return back()->with('success', 'Order marked as dispatched.');
    }

    public function destroy(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->belongsToMerchant($request->user()->merchant), 403);

        if (! in_array($order->status(), [OrderStatus::Draft, OrderStatus::Cancelled, OrderStatus::Returned], true)) {
            return back()->withErrors(['order' => 'Cancel this order before deleting it, so its stock is released.']);
        }

        ActivityLog::record($order->merchant_id, 'order.deleted', "Deleted order #{$order->order_number}.", 'Order', $order->id);
        $order->delete();

        return redirect()->route('orders.index')->with('success', 'Order deleted.');
    }

    /**
     * Products (with variants) for the order editor.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogFor(Merchant $merchant): array
    {
        return $merchant->products()
            ->where('is_active', true)
            ->with(['variants' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'price' => (float) $p->price,
                'track_stock' => $p->track_stock,
                'available' => $p->available,
                'variants' => $p->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'price' => $v->price !== null ? (float) $v->price : null,
                    'available' => $v->available,
                ])->values(),
            ])->all();
    }

    private function rules(Merchant $merchant): array
    {
        return [
            'customer_name' => 'required|string|max:255',
            'customer_phone' => ['required', 'string', 'regex:/^[\d\s\+\-\(\)]+$/', 'max:50'],
            'shipping_city' => 'required|string|max:255',
            'shipping_neighborhood' => 'nullable|string|max:255',
            'shipping_street' => 'required|string|max:500',
            'shipping_notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'nullable|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.name' => 'required_without:items.*.product_id|nullable|string|max:255',
            'items.*.qty' => 'required|integer|min:1|max:10000',
            'items.*.price' => 'required_without:items.*.product_id|nullable|numeric|min:0|max:1000000',
            'shipping_cost' => 'nullable|numeric|min:0|max:100000',
            'payment_method' => 'required|in:cod,bank_transfer,online',
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('merchant_id', $merchant->id)],
            'conversation_id' => ['nullable', Rule::exists('conversations', 'id')->where('merchant_id', $merchant->id)],
            'internal_notes' => 'nullable|string|max:2000',
            'coupon_code' => 'nullable|string|max:50',
            'confirm' => 'nullable|boolean',
        ];
    }

    private function messages(): array
    {
        return [
            'customer_name.required' => 'Customer name is required.',
            'customer_phone.required' => 'Phone number is required.',
            'customer_phone.regex' => 'Please enter a valid phone number (digits, +, - allowed).',
            'shipping_city.required' => 'City is required.',
            'shipping_street.required' => 'Address is required.',
            'items.required' => 'Add at least one item.',
            'items.*.name.required_without' => 'Each item needs a name.',
            'items.*.qty.min' => 'Quantity must be at least 1.',
            'items.*.price.required_without' => 'Each custom item needs a price.',
        ];
    }

    private function input(array $validated, Merchant $merchant): array
    {
        $input = $validated;
        // Link the order to the conversation's contact when none was given.
        if (empty($input['contact_id']) && ! empty($input['conversation_id'])) {
            $input['contact_id'] = $merchant->conversations()->whereKey($input['conversation_id'])->value('contact_id');
        }
        if (! $merchant->hasFeature('coupons')) {
            unset($input['coupon_code']);
        }
        unset($input['confirm']);

        return $input;
    }
}
