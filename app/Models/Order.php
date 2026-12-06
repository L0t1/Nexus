<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\StockState;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Orders are created and moved between statuses only through
 * App\Services\OrderService, which keeps stock, totals and the audit trail
 * consistent. `items` is a JSON snapshot of the order_items rows, kept for
 * exports, invoices and older screens.
 */
class Order extends Model
{
    use BelongsToMerchant, HasFactory, SoftDeletes;

    protected $fillable = [
        'merchant_id',
        'contact_id',
        'conversation_id',
        'created_by',
        'source',
        'idempotency_key',
        'order_number',
        'customer_name',
        'customer_phone',
        'shipping_city',
        'shipping_neighborhood',
        'shipping_street',
        'shipping_notes',
        'items',
        'subtotal',
        'shipping_cost',
        'discount_amount',
        'total',
        'currency',
        'tax_rate',
        'tax_amount',
        'coupon_id',
        'payment_method',
        'payment_status',
        'courier_provider',
        'courier_id',
        'courier_fee',
        'tracking_number',
        'waybill_path',
        'fulfillment_status',
        'confirmed_at',
        'dispatched_at',
        'delivered_at',
        'cancelled_at',
        'returned_at',
        'cancel_reason',
        'is_ai_generated',
        'ai_confidence',
        'internal_notes',
    ];

    protected $casts = [
        'items' => 'array',
        'ai_confidence' => 'array',
        'subtotal' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'courier_fee' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'returned_at' => 'datetime',
        'paid_at' => 'datetime',
        'settled_at' => 'datetime',
        'is_ai_generated' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                // Example: NX-20261205-ABC12D, dated in the shop's time zone.
                $order->order_number = 'NX-'.Merchant::dateStamp($order->merchant_id).'-'.strtoupper(Str::random(6));

            }
        });
    }

    // ─── Relationships ────────────────────────────

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->latest();
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class)->withTrashed();
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CourierSettlement::class, 'courier_settlement_id');
    }

    public function orderForm(): BelongsTo
    {
        return $this->belongsTo(OrderForm::class)->withTrashed();
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    public function csatSurvey(): HasOne
    {
        return $this->hasOne(CsatSurvey::class);
    }

    // ─── Scopes ───────────────────────────────────

    public function scopePending($query)
    {
        return $query->whereIn('fulfillment_status', ['draft', 'confirmed']);
    }

    public function scopeInTransit($query)
    {
        return $query->whereIn('fulfillment_status', ['dispatched', 'in_transit', 'out_for_delivery']);
    }

    public function scopeCompleted($query)
    {
        return $query->where('fulfillment_status', 'delivered');
    }

    /** Orders that count as sales: confirmed or later, not cancelled or returned. */
    public function scopeCountable($query)
    {
        return $query->whereIn('fulfillment_status', ['confirmed', 'dispatched', 'in_transit', 'out_for_delivery', 'delivered']);
    }

    /** Delivered cash-on-delivery orders whose money the courier still owes the merchant. */
    public function scopeCodPending($query)
    {
        return $query->where('payment_method', 'cod')
            ->where('fulfillment_status', 'delivered')
            ->where('payment_status', 'collected')
            ->whereNotNull('courier_id')
            ->whereNull('courier_settlement_id');
    }

    // ─── Helpers ──────────────────────────────────

    public function getFullShippingAddressAttribute(): string
    {
        return collect([
            $this->shipping_street,
            $this->shipping_neighborhood,
            $this->shipping_city,
        ])->filter()->implode(', ');
    }

    public function status(): OrderStatus
    {
        return OrderStatus::tryFrom((string) $this->fulfillment_status) ?? OrderStatus::Draft;
    }

    public function stockState(): StockState
    {
        return StockState::tryFrom((string) $this->stock_state) ?? StockState::None;
    }

    public function canBeDispatched(): bool
    {
        return $this->status()->canTransitionTo(OrderStatus::Dispatched);
    }

    public function trackingLink(): ?string
    {
        return $this->courier?->trackingLink($this->tracking_number);
    }
}
