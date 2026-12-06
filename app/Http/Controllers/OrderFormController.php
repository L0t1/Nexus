<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\OrderForm;
use App\Models\Scopes\MerchantScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Merchant-side management of hosted order forms. */
class OrderFormController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        $forms = $merchant->orderForms()->latest()->get()->map(fn (OrderForm $f) => $f->only([
            'id', 'slug', 'title', 'description', 'product_ids', 'payment_methods', 'shipping_cost',
            'free_shipping_over', 'auto_confirm', 'ask_email', 'success_message', 'accent_color',
            'is_active', 'submissions_count',
        ]) + [
            'url' => $f->publicUrl(),
            'orders_count' => $f->orders()->count(),
            'confirmed_count' => $f->orders()->countable()->count(),
        ]);

        return Inertia::render('OrderForms/Index', [
            'forms' => $forms,
            'products' => $merchant->products()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $data = $this->validated($request, $merchant->id);
        $wanted = isset($data['slug']) ? strtolower($data['slug']) : null;
        $data['slug'] = $wanted && ! OrderForm::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('slug', $wanted)->exists()
            ? $wanted
            : OrderForm::uniqueSlug($wanted ?? $merchant->business_name ?? $data['title']);

        $form = $merchant->orderForms()->create($data);
        ActivityLog::record($merchant->id, 'order_form.created', "Created order form \"{$form->title}\".", 'OrderForm', $form->id);

        return back()->with('success', 'Order form created. Share its link with your customers.');
    }

    public function update(Request $request, OrderForm $orderForm): RedirectResponse
    {
        abort_unless($orderForm->belongsToMerchant($request->user()->merchant), 403);

        $data = $this->validated($request, $orderForm->merchant_id, $orderForm);
        unset($data['slug']);
        $orderForm->update($data);

        return back()->with('success', 'Order form saved.');
    }

    public function destroy(Request $request, OrderForm $orderForm): RedirectResponse
    {
        abort_unless($orderForm->belongsToMerchant($request->user()->merchant), 403);

        // Soft delete: the link stops working, past orders keep their form.
        $orderForm->delete();

        return back()->with('success', 'Order form deleted. Its link no longer works.');
    }

    private function validated(Request $request, int $merchantId, ?OrderForm $form = null): array
    {
        $validated = $request->validate([
            'title' => 'required|string|max:120',
            'slug' => ['nullable', 'string', 'max:60', 'alpha_dash'],
            'description' => 'nullable|string|max:2000',
            'all_products' => 'boolean',
            'product_ids' => 'array|max:200',
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('merchant_id', $merchantId)->whereNull('deleted_at')],
            'payment_methods' => 'required|array|min:1',
            'payment_methods.*' => Rule::in(OrderForm::PAYMENT_METHODS),
            'shipping_cost' => 'required|numeric|min:0|max:100000',
            'free_shipping_over' => 'nullable|numeric|min:0|max:10000000',
            'auto_confirm' => 'boolean',
            'ask_email' => 'boolean',
            'success_message' => 'nullable|string|max:1000',
            'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_active' => 'boolean',
        ]);

        if ($validated['all_products'] ?? true) {
            $validated['product_ids'] = null;
        } elseif (empty($validated['product_ids'])) {
            throw ValidationException::withMessages(['product_ids' => 'Choose at least one product, or offer all products.']);
        }
        unset($validated['all_products']);

        return $validated;
    }
}
