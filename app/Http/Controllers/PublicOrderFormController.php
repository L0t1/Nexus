<?php

namespace App\Http\Controllers;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Exceptions\OrderException;
use App\Models\Contact;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderForm;
use App\Models\Product;
use App\Models\Scopes\MerchantScope;
use App\Services\OrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public side of hosted order forms (/f/{slug}). No account needed.
 *
 * Abuse controls: a per-IP rate limit ("order-form"), a hidden honeypot
 * field, prices and products taken only from the catalogue, quantities
 * capped, and an idempotency token so a double submit makes one order.
 */
class PublicOrderFormController extends Controller
{
    private const MAX_QTY = 20;

    public function show(string $slug): Response
    {
        [$form, $merchant] = $this->resolve($slug);

        return Inertia::render('OrderForms/Public', [
            'form' => [
                'slug' => $form->slug,
                'title' => $form->title,
                'description' => $form->description,
                'payment_methods' => $form->paymentMethods(),
                'shipping_cost' => (float) $form->shipping_cost,
                'free_shipping_over' => $form->free_shipping_over !== null ? (float) $form->free_shipping_over : null,
                'ask_email' => $form->ask_email,
                'accent_color' => $form->accent_color,
            ],
            'merchant' => [
                'name' => $merchant->business_name,
                'city' => $merchant->city,
                'currency' => $merchant->currency(),
                'logo_url' => $merchant->logo_path ? asset('storage/'.$merchant->logo_path) : null,
                'tax_note' => (float) $merchant->default_tax_rate > 0 && ! $merchant->tax_inclusive
                    ? (float) $merchant->default_tax_rate : null,
            ],
            'products' => $form->productsQuery()
                ->with(['variants' => fn ($q) => $q->where('is_active', true)])
                ->withCount('variants')
                ->orderBy('name')->get()
                ->map(fn (Product $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'description' => $p->description,
                    'price' => (float) $p->price,
                    'image_url' => $p->image_url,
                    'has_variants' => $p->variants_count > 0,
                    'max' => $p->track_stock && $p->variants_count === 0 ? min(self::MAX_QTY, $p->available) : self::MAX_QTY,
                    'variants' => $p->variants
                        ->filter(fn ($v) => ! $p->track_stock || $v->available > 0)
                        ->map(fn ($v) => [
                            'id' => $v->id,
                            'name' => $v->name,
                            'price' => (float) ($v->price ?? $p->price),
                            'max' => $p->track_stock ? min(self::MAX_QTY, $v->available) : self::MAX_QTY,
                        ])->values(),
                ])
                // Hide products that are sold out, or whose options all are.
                ->filter(fn ($p) => $p['has_variants'] ? $p['variants']->isNotEmpty() : $p['max'] > 0)
                ->values(),
        ]);
    }

    public function submit(Request $request, string $slug, OrderService $orders): RedirectResponse
    {
        [$form, $merchant] = $this->resolve($slug);

        // Bots fill every field; people never see this one.
        if (filled($request->input('website'))) {
            return redirect()->route('order-forms.public', $slug);
        }

        $validated = $request->validate([
            'token' => 'required|uuid',
            'customer_name' => 'required|string|max:120',
            'customer_phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-\(\)]{6,}$/'],
            'email' => [$form->ask_email ? 'nullable' : 'prohibited', 'email:rfc', 'max:190'],
            'shipping_city' => 'required|string|max:120',
            'shipping_neighborhood' => 'nullable|string|max:120',
            'shipping_street' => 'required|string|max:300',
            'shipping_notes' => 'nullable|string|max:500',
            'payment_method' => ['required', 'in:'.implode(',', $form->paymentMethods())],
            'items' => 'required|array|min:1|max:30',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.qty' => 'required|integer|min:1|max:'.self::MAX_QTY,
        ], [
            'customer_phone.regex' => 'Please enter a valid phone number.',
            'items.required' => 'Choose at least one product.',
        ]);

        $allowed = $form->productsQuery()->pluck('id')->all();
        foreach ($validated['items'] as $i => $item) {
            if (! in_array((int) $item['product_id'], $allowed, true)) {
                return back()->withErrors(["items.{$i}.product_id" => 'This product is no longer available.'])->withInput();
            }
        }

        // Refuse orders we already know cannot be filled, before saving anything.
        if ($error = $this->availabilityError($merchant, $validated['items'])) {
            return back()->withErrors($error)->withInput();
        }

        $idempotencyKey = 'form-'.$form->id.'-'.$validated['token'];
        $existing = Order::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('merchant_id', $merchant->id)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $this->toThanks($form, $existing);
        }

        $contact = $this->contactFor($merchant, $validated);

        try {
            $order = $orders->create($merchant, [
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'shipping_city' => $validated['shipping_city'],
                'shipping_neighborhood' => $validated['shipping_neighborhood'] ?? null,
                'shipping_street' => $validated['shipping_street'],
                'shipping_notes' => $validated['shipping_notes'] ?? null,
                'payment_method' => $validated['payment_method'],
                'shipping_cost' => (float) $form->shipping_cost,
                'free_shipping_over' => $form->free_shipping_over,
                'items' => array_map(fn ($i) => [
                    'product_id' => (int) $i['product_id'],
                    'variant_id' => ! empty($i['variant_id']) ? (int) $i['variant_id'] : null,
                    'qty' => (int) $i['qty'],
                ], $validated['items']),
                'contact_id' => $contact->id,
                'order_form_id' => $form->id,
                'idempotency_key' => $idempotencyKey,
            ], OrderSource::Form, null, confirm: false, trustPrices: false);
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        }

        $form->increment('submissions_count');

        if ($form->auto_confirm && $order->status() === OrderStatus::Draft) {
            try {
                $orders->transition($order, OrderStatus::Confirmed);
            } catch (OrderException $e) {
                // Plan limit reached or stock taken a moment ago: keep the
                // order as a draft for the merchant rather than lose it.
                report($e);
            }
        }

        return $this->toThanks($form, $order);
    }

    private function toThanks(OrderForm $form, Order $order): RedirectResponse
    {
        return redirect()->to(URL::temporarySignedRoute('order-forms.thanks', now()->addDay(), [
            'slug' => $form->slug,
            'order' => $order->order_number,
        ]));
    }

    public function thanks(Request $request, string $slug, string $order): Response
    {
        [$form, $merchant] = $this->resolve($slug);

        $record = Order::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchant->id)
            ->where('order_form_id', $form->id)
            ->where('order_number', $order)
            ->with('orderItems')
            ->firstOrFail();

        return Inertia::render('OrderForms/Thanks', [
            'form' => ['slug' => $form->slug, 'title' => $form->title, 'accent_color' => $form->accent_color, 'success_message' => $form->success_message],
            'merchant' => ['name' => $merchant->business_name, 'currency' => $merchant->currency()],
            'order' => [
                'number' => $record->order_number,
                'status' => $record->fulfillment_status,
                'items' => $record->orderItems->map(fn ($l) => ['name' => $l->displayName(), 'qty' => $l->quantity, 'total' => (float) $l->line_total]),
                'subtotal' => (float) $record->subtotal,
                'discount' => (float) $record->discount_amount,
                'tax' => (float) $record->tax_amount,
                'shipping' => (float) $record->shipping_cost,
                'total' => (float) $record->total,
                'payment_method' => $record->payment_method,
            ],
        ]);
    }

    /** @return array{0: OrderForm, 1: Merchant} */
    private function resolve(string $slug): array
    {
        $form = OrderForm::withoutGlobalScope(MerchantScope::class)->where('slug', $slug)->where('is_active', true)->firstOrFail();
        $merchant = Merchant::whereKey($form->merchant_id)->where('is_active', true)->firstOrFail();
        abort_unless($merchant->hasFeature('order_forms'), 404);

        return [$form, $merchant];
    }

    /** @return array<string, string>|null */
    private function availabilityError(Merchant $merchant, array $items): ?array
    {
        foreach ($items as $i => $item) {
            $product = Product::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)->find($item['product_id']);
            if (! $product) {
                return ["items.{$i}.product_id" => 'This product is no longer available.'];
            }
            $hasVariants = $product->variants()->exists();
            $variant = ! empty($item['variant_id']) ? $product->variants()->where('is_active', true)->find($item['variant_id']) : null;
            if ($hasVariants && ! $variant) {
                return ["items.{$i}.variant_id" => "Choose an option for {$product->name}."];
            }
            if ($product->track_stock) {
                $available = ($variant ?? $product)->available;
                if ($item['qty'] > $available) {
                    return ["items.{$i}.qty" => OrderException::insufficientStock($product->name.($variant ? " ({$variant->name})" : ''), $available)->getMessage()];
                }
            }
        }

        return null;
    }

    private function contactFor(Merchant $merchant, array $data): Contact
    {
        $digits = preg_replace('/\D+/', '', $data['customer_phone']);

        $contact = Contact::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->where(fn ($q) => $q->where('phone', $data['customer_phone'])
                ->orWhere(fn ($q) => $q->where('platform', 'form')->where('external_id', 'form:'.$digits)))
            ->first();

        if ($contact) {
            $contact->forceFill(array_filter([
                'email' => $contact->email ?: ($data['email'] ?? null),
                'city' => $contact->city ?: $data['shipping_city'],
                'last_contacted_at' => now(),
            ]))->save();

            return $contact;
        }

        return Contact::withoutGlobalScope(MerchantScope::class)->create([
            'merchant_id' => $merchant->id,
            'platform' => 'form',
            'external_id' => 'form:'.$digits,
            'name' => $data['customer_name'],
            'phone' => $data['customer_phone'],
            'email' => $data['email'] ?? null,
            'city' => $data['shipping_city'],
            'neighborhood' => $data['shipping_neighborhood'] ?? null,
            'street_address' => $data['shipping_street'],
            'last_contacted_at' => now(),
        ]);
    }
}
