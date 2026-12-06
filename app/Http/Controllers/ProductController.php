<?php

namespace App\Http\Controllers;

use App\Enums\StockMovementType;
use App\Exceptions\OrderException;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function __construct(private ProductService $products) {}

    public function index(Request $request): Response
    {
        $products = $request->user()->merchant->products()
            ->with('variants')
            ->when($request->input('search'), fn ($q, $search) => Search::apply($q, ['name', 'sku'], (string) $search))
            ->when($request->input('category'), fn ($q, $category) => $q->where('category', (string) $category))
            ->when($request->input('stock') === 'low', fn ($q) => $q->where('track_stock', true)->whereRaw('stock - reserved <= 5'))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Products/Index', [
            'products' => $products,
            'filters' => $request->only(['search', 'stock', 'category']),
            'categories' => $request->user()->merchant->products()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        $validated = $this->validated($request, null);

        if ($request->hasFile('image')) {
            $validated['image_path'] = $request->file('image')->store('products', 'public');
        }

        try {
            $product = $this->products->save($merchant, null, $validated, $request->user());
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        }

        ActivityLog::record($merchant->id, 'product.created', "Created product: {$product->name}.", 'Product', $product->id, ['name' => $product->name]);

        return back()->with('success', 'Product created.');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $merchant = $request->user()->merchant;
        abort_unless($product->belongsToMerchant($merchant), 403);

        $validated = $this->validated($request, $product);

        if ($request->hasFile('image')) {
            if ($product->image_path) {
                Storage::disk('public')->delete($product->image_path);
            }
            $validated['image_path'] = $request->file('image')->store('products', 'public');
        }

        try {
            $this->products->save($merchant, $product, $validated, $request->user());
        } catch (OrderException $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        }

        ActivityLog::record($merchant->id, 'product.updated', "Updated product: {$product->name}.", 'Product', $product->id, ['name' => $product->name]);

        return back()->with('success', 'Product updated.');
    }

    /** Record goods received, or a correction, without editing the whole product. */
    public function adjustStock(Request $request, Product $product, InventoryService $inventory): RedirectResponse
    {
        abort_unless($product->belongsToMerchant($request->user()->merchant), 403);

        $validated = $request->validate([
            'variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('product_id', $product->id)],
            'type' => 'required|in:restock,adjustment',
            'quantity' => 'required|integer|between:-100000,100000|not_in:0',
            'note' => 'nullable|string|max:255',
        ]);

        $variant = ! empty($validated['variant_id']) ? $product->variants()->find($validated['variant_id']) : null;
        if (! $variant && $product->variants()->exists()) {
            return back()->withErrors(['variant_id' => 'Choose which option the stock is for.']);
        }

        $row = $variant ?? $product;
        $type = StockMovementType::from($validated['type']);
        $quantity = $type === StockMovementType::Restock ? abs($validated['quantity']) : $validated['quantity'];

        $inventory->setStock($product, $variant, $row->stock + $quantity, $request->user(), $validated['note'] ?? null, $type);
        if ($variant) {
            $inventory->syncProductTotals($product);
        }

        return back()->with('success', 'Stock updated.');
    }

    public function movements(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->belongsToMerchant($request->user()->merchant), 403);

        $movements = $product->stockMovements()
            ->with(['variant:id,name', 'order:id,order_number', 'user:id,name'])
            ->limit(100)
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'type' => $m->type,
                'variant' => $m->variant?->name,
                'stock_change' => $m->stock_change,
                'reserved_change' => $m->reserved_change,
                'stock_after' => $m->stock_after,
                'reserved_after' => $m->reserved_after,
                'note' => $m->note,
                'order' => $m->order ? ['id' => $m->order->id, 'number' => $m->order->order_number] : null,
                'user' => $m->user?->name,
                'created_at' => $m->created_at,
            ]);

        return response()->json(['movements' => $movements]);
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        abort_unless($product->belongsToMerchant($request->user()->merchant), 403);

        if ($product->reserved > 0) {
            return back()->withErrors(['product' => 'This product has stock reserved for open orders. Ship or cancel them first, or turn the product off.']);
        }

        ActivityLog::record($request->user()->merchant_id, 'product.deleted', "Deleted product: {$product->name}.", 'Product', $product->id, ['name' => $product->name]);
        $product->delete();

        return back()->with('success', 'Product deleted.');
    }

    private function validated(Request $request, ?Product $product): array
    {
        // Multipart forms send booleans and nested arrays as strings.
        $request->merge([
            'track_stock' => $request->boolean('track_stock', true),
            'is_active' => $request->boolean('is_active', true),
            'variants' => collect($request->input('variants', []))->map(fn ($v) => array_merge($v, [
                'is_active' => filter_var($v['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ]))->all(),
        ]);

        $merchantId = $request->user()->merchant_id;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => [
                'nullable', 'string', 'max:255',
                Rule::unique('products')->where(fn ($q) => $q->where('merchant_id', $merchantId)->whereNull('deleted_at'))->ignore($product?->id),
            ],
            'description' => 'nullable|string|max:5000',
            'category' => 'nullable|string|max:100',
            'cost_price' => 'nullable|numeric|min:0|max:1000000',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'price' => 'required|numeric|min:0|max:1000000',
            'stock' => 'nullable|integer|min:0|max:1000000',
            'track_stock' => 'boolean',
            'is_active' => 'boolean',
            'variants' => 'array|max:100',
            'variants.*.id' => 'nullable|integer',
            'variants.*.name' => 'required|string|max:100|distinct',
            'variants.*.sku' => 'nullable|string|max:255',
            'variants.*.price' => 'nullable|numeric|min:0|max:1000000',
            'variants.*.stock' => 'nullable|integer|min:0|max:1000000',
            'variants.*.is_active' => 'boolean',
        ], [
            'variants.*.name.required' => 'Each option needs a name, such as "Red / M".',
            'variants.*.name.distinct' => 'Two options have the same name.',
        ]);
        unset($validated['image']);

        return $validated;
    }
}
