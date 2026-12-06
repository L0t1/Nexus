<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Courier;
use App\Models\CourierSettlement;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Scopes\MerchantScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Couriers the merchant works with, and reconciliation of the cash-on-delivery
 * money couriers collect. No courier API is called: tracking numbers and
 * delivery statuses are entered by the merchant.
 */
class DeliveryController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;
        $canReconcile = $merchant->hasFeature('cod_reconciliation');

        $couriers = $merchant->couriers()->orderByDesc('is_active')->orderBy('name')->get()->map(function (Courier $c) {
            $inTransit = $c->orders()->inTransit()->count();
            $owed = $c->orders()->codPending();

            return $c->only(['id', 'name', 'phone', 'tracking_url', 'fee_per_parcel', 'notes', 'is_active']) + [
                'in_transit' => $inTransit,
                'owed_count' => (clone $owed)->count(),
                'owed_amount' => round((float) (clone $owed)->sum('total'), 2),
            ];
        });

        $unsettled = $canReconcile
            ? Order::codPending()->with('courier:id,name')
                ->orderBy('delivered_at')
                ->get(['id', 'order_number', 'customer_name', 'total', 'courier_fee', 'courier_id', 'delivered_at', 'tracking_number'])
            : collect();

        $settlements = $canReconcile
            ? $merchant->settlements()->with(['courier:id,name', 'creator:id,name', 'orders:id,order_number,total,courier_settlement_id'])
                ->latest('settled_on')->latest('id')->limit(50)->get()
            : collect();

        return Inertia::render('Delivery/Index', [
            'couriers' => $couriers,
            'unsettled' => $unsettled,
            'settlements' => $settlements,
            'canReconcile' => $canReconcile,
        ]);
    }

    public function storeCourier(Request $request): RedirectResponse
    {
        $courier = $request->user()->merchant->couriers()->create($this->validateCourier($request));
        ActivityLog::record($courier->merchant_id, 'courier.created', "Added courier {$courier->name}.", 'Courier', $courier->id);

        return back()->with('success', 'Courier added.');
    }

    public function updateCourier(Request $request, Courier $courier): RedirectResponse
    {
        abort_unless($courier->belongsToMerchant($request->user()->merchant), 403);
        $courier->update($this->validateCourier($request));

        return back()->with('success', 'Courier updated.');
    }

    public function destroyCourier(Request $request, Courier $courier): RedirectResponse
    {
        abort_unless($courier->belongsToMerchant($request->user()->merchant), 403);

        if ($courier->orders()->codPending()->exists()) {
            return back()->withErrors(['courier' => 'This courier still owes cash for delivered orders. Record a settlement first.']);
        }

        // Soft delete: past orders and settlements keep their courier.
        $courier->delete();

        return back()->with('success', 'Courier removed.');
    }

    /**
     * Record money received from a courier for a set of delivered COD orders.
     * difference = received - (expected - fees); negative means the courier
     * paid less than owed.
     */
    public function storeSettlement(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        $validated = $request->validate([
            'courier_id' => ['required', 'integer', Rule::exists('couriers', 'id')->where('merchant_id', $merchant->id)],
            'order_ids' => 'required|array|min:1|max:500',
            'order_ids.*' => 'integer',
            'received_amount' => 'required|numeric|min:0|max:10000000',
            'fees_amount' => 'nullable|numeric|min:0|max:10000000',
            'settled_on' => 'required|date|before_or_equal:today',
            'reference' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        $settlement = DB::transaction(function () use ($validated, $merchant, $request) {
            $orders = Order::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
                ->whereIn('id', $validated['order_ids'])
                ->where('courier_id', $validated['courier_id'])
                ->codPending()
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count(array_unique($validated['order_ids']))) {
                abort(back()->withErrors(['order_ids' => 'Some of the selected orders are already settled or are not owed by this courier. Reload and try again.']));
            }

            $expected = round((float) $orders->sum('total'), 2);
            $fees = round((float) ($validated['fees_amount'] ?? $orders->sum('courier_fee')), 2);
            $received = round((float) $validated['received_amount'], 2);

            $settlement = CourierSettlement::create([
                'merchant_id' => $merchant->id,
                'courier_id' => $validated['courier_id'],
                'created_by' => $request->user()->id,
                'reference' => $validated['reference'] ?? null,
                'settled_on' => $validated['settled_on'],
                'order_count' => $orders->count(),
                'expected_amount' => $expected,
                'fees_amount' => $fees,
                'received_amount' => $received,
                'difference' => round($received - ($expected - $fees), 2),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($orders as $order) {
                $order->forceFill(['courier_settlement_id' => $settlement->id, 'settled_at' => now()])->save();
                OrderEvent::log($order, 'settled', 'Cash received from the courier'.($settlement->reference ? " (ref {$settlement->reference})" : '').'.', ['settlement_id' => $settlement->id], $request->user()->id);
            }

            return $settlement;
        });

        ActivityLog::record($merchant->id, 'settlement.created', "Recorded a courier settlement of {$settlement->received_amount} for {$settlement->order_count} orders.", 'CourierSettlement', $settlement->id);

        $message = (float) $settlement->difference === 0.0
            ? 'Settlement recorded. The amounts match.'
            : 'Settlement recorded with a difference of '.number_format((float) $settlement->difference, 2).'.';

        return back()->with('success', $message);
    }

    private function validateCourier(Request $request): array
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^[\d\s\+\-\(\)]*$/'],
            'tracking_url' => ['nullable', 'string', 'max:500', function ($attr, $value, $fail) {
                if (! $value) {
                    return;
                }
                if (! str_contains($value, '{tracking}')) {
                    $fail('Put {tracking} in the link where the tracking number goes.');

                    return;
                }
                $probe = str_replace('{tracking}', 'X', $value);
                if (! filter_var($probe, FILTER_VALIDATE_URL) || ! in_array(parse_url($probe, PHP_URL_SCHEME), ['http', 'https'], true)) {
                    $fail('Enter a full link starting with https://.');
                }
            }],
            'fee_per_parcel' => 'nullable|numeric|min:0|max:100000',
            'notes' => 'nullable|string|max:1000',
            'is_active' => 'boolean',
        ]);

        return $validated + ['is_active' => true];
    }
}
