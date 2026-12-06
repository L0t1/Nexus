<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class OrderForm extends Model
{
    use BelongsToMerchant, SoftDeletes;

    public const PAYMENT_METHODS = ['cod', 'bank_transfer'];

    protected $fillable = [
        'merchant_id', 'slug', 'title', 'description', 'product_ids', 'payment_methods',
        'shipping_cost', 'free_shipping_over', 'auto_confirm', 'ask_email', 'success_message',
        'accent_color', 'is_active',
    ];

    protected $casts = [
        'product_ids' => 'array',
        'payment_methods' => 'array',
        'shipping_cost' => 'decimal:2',
        'free_shipping_over' => 'decimal:2',
        'auto_confirm' => 'boolean',
        'ask_email' => 'boolean',
        'is_active' => 'boolean',
        'submissions_count' => 'integer',
    ];

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function publicUrl(): string
    {
        return route('order-forms.public', $this->slug);
    }

    /** @return list<string> */
    public function paymentMethods(): array
    {
        $methods = array_values(array_intersect($this->payment_methods ?: ['cod'], self::PAYMENT_METHODS));

        return $methods ?: ['cod'];
    }

    /**
     * Products a customer may order on this form.
     *
     * @return Builder<Product>
     */
    public function productsQuery(): Builder
    {
        return Product::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $this->merchant_id)
            ->sellable()
            ->when($this->product_ids !== null, fn ($q) => $q->whereIn('id', $this->product_ids));
    }

    public function shippingFor(float $subtotal): float
    {
        if ($this->free_shipping_over !== null && $subtotal >= (float) $this->free_shipping_over) {
            return 0.0;
        }

        return (float) $this->shipping_cost;
    }

    public static function uniqueSlug(string $base): string
    {
        $base = Str::slug($base) ?: 'order';
        $base = Str::limit($base, 60, '');
        do {
            $slug = $base.'-'.Str::lower(Str::random(5));
        } while (static::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('slug', $slug)->exists());

        return $slug;
    }
}
