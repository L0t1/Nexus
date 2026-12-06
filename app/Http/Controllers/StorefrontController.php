<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use App\Models\Product;
use App\Models\Scopes\MerchantScope;
use Illuminate\Http\Request;
use Inertia\Inertia;

class StorefrontController extends Controller
{
    /**
     * Public storefront page — no auth required.
     * Accessible at /shop/{slug}
     */
    public function show(string $slug)
    {
        $merchant = Merchant::where('business_slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();
        // The storefront is a Pro feature; a shop without it has no public page.
        abort_unless($merchant->hasFeature('storefront'), 404);

        // Public page: a signed-in visitor from another shop must still see this shop's products.
        $products = Product::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->sellable()
            ->orderBy('name')
            ->get(['id', 'name', 'description', 'price', 'image_path', 'stock', 'reserved', 'track_stock'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'description' => $p->description,
                'price' => $p->price,
                'image_url' => $p->image_url,
                'stock' => $p->track_stock ? $p->available : null,
            ]);

        return Inertia::render('Storefront/Show', [
            'merchant' => [
                'business_name' => $merchant->business_name,
                'phone' => $merchant->phone,
                'city' => $merchant->city,
                'country' => $merchant->country,
                'logo_path' => $merchant->logo_path,
                'default_currency' => $merchant->default_currency ?? 'EUR',
            ],
            'products' => $products,
            'slug' => $slug,
        ]);
    }

    /**
     * Merchant-facing storefront settings (embedded in Settings or standalone).
     */
    public function settings(Request $request)
    {
        $merchant = $request->user()->merchant;
        $products = $merchant->products()->where('is_active', true)->count();

        return Inertia::render('Storefront/Settings', [
            'storefrontUrl' => url("/shop/{$merchant->business_slug}"),
            'productCount' => $products,
            'slug' => $merchant->business_slug,
        ]);
    }
}
