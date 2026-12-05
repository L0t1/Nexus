<?php

namespace App\Http\Controllers;

use App\Channels\ChannelApiException;
use App\Channels\Meta\MetaGraph;
use App\Models\ActivityLog;
use App\Models\Channel;
use App\Models\Merchant;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pushes active products to the Meta commerce catalog linked to the
 * merchant's WhatsApp number, through the Catalog Batch API
 * (POST /{catalog_id}/items_batch, upserting by the item's "id").
 *
 * Uses the WhatsApp channel's own token. That token must have access to the
 * catalog (catalog management in Meta Business Manager); when it does not,
 * Meta's error is shown as is. Meta processes batches asynchronously, so a
 * successful call means "accepted", and item-level problems appear in
 * Commerce Manager.
 */
class WhatsAppCatalogController extends Controller
{
    private const CHUNK = 1000;

    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;
        $channel = $this->channel($merchant);

        return Inertia::render('WhatsAppCatalog/Index', [
            'products' => $merchant->products()->where('is_active', true)->withCount('variants')->orderBy('name')
                ->get(['id', 'name', 'sku', 'price', 'stock', 'reserved', 'track_stock', 'image_path'])
                ->map(fn (Product $p) => [
                    'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'price' => (float) $p->price,
                    'available' => $p->track_stock ? $p->available : null, 'image_url' => $p->image_url,
                    'variants_count' => $p->variants_count,
                ]),
            'hasChannel' => $channel !== null,
            'catalogId' => $channel?->setting('catalog_id'),
            'lastSync' => $channel?->setting('catalog_last_sync'),
            'currency' => $merchant->currency(),
        ]);
    }

    public function sync(Request $request, MetaGraph $graph): JsonResponse
    {
        $merchant = $request->user()->merchant;
        $channel = $this->channel($merchant);
        $catalogId = $channel?->setting('catalog_id');
        $token = $channel?->credentials['whatsapp_token'] ?? null;

        if (! $channel || ! $catalogId || ! $token) {
            return response()->json(['success' => false, 'error' => 'Connect a WhatsApp number in Channels and save its catalog ID first.'], 422);
        }

        [$items, $skipped] = $this->items($merchant);
        if (! $items) {
            return response()->json(['success' => false, 'error' => 'No product can be sent yet.', 'skipped' => $skipped], 422);
        }

        $accepted = 0;
        $warnings = [];
        $handles = [];

        try {
            foreach (array_chunk($items, self::CHUNK) as $chunk) {
                $result = $graph->post("{$catalogId}/items_batch", [
                    'item_type' => 'PRODUCT_ITEM',
                    'allow_upsert' => true,
                    'requests' => json_encode(array_map(fn ($data) => ['method' => 'UPDATE', 'data' => $data], $chunk)),
                ], $token);

                $handles = array_merge($handles, $result['handles'] ?? []);
                $rejected = collect($result['validation_status'] ?? [])->filter(fn ($s) => ! empty($s['errors']));
                $accepted += count($chunk) - $rejected->count();
                foreach ($result['validation_status'] ?? [] as $status) {
                    foreach (array_merge($status['errors'] ?? [], $status['warnings'] ?? []) as $issue) {
                        $warnings[] = ($status['retailer_id'] ?? '?').': '.($issue['message'] ?? 'issue');
                    }
                }
            }
        } catch (ChannelApiException $e) {
            return response()->json(['success' => false, 'error' => 'Meta refused the update: '.$e->getMessage(), 'skipped' => $skipped], 502);
        }

        $channel->forceFill(['settings' => array_merge($channel->settings ?? [], [
            'catalog_last_sync' => ['at' => now()->toISOString(), 'accepted' => $accepted, 'handles' => array_slice($handles, 0, 10)],
        ])])->save();

        ActivityLog::record($merchant->id, 'catalog.synced', "Sent {$accepted} catalog items to WhatsApp.", null, null, [
            'accepted' => $accepted, 'skipped' => count($skipped), 'warnings' => count($warnings),
        ]);

        return response()->json([
            'success' => true,
            'accepted' => $accepted,
            'total' => count($items),
            'skipped' => $skipped,
            'warnings' => array_slice($warnings, 0, 50),
        ]);
    }

    public function saveCatalogId(Request $request): RedirectResponse
    {
        $channel = $this->channel($request->user()->merchant);
        if (! $channel) {
            return back()->with('error', 'Connect a WhatsApp number in Channels first.');
        }

        $validated = $request->validate(['catalog_id' => ['required', 'string', 'max:40', 'regex:/^\d{5,40}$/']], [
            'catalog_id.regex' => 'A catalog ID is the number shown in Commerce Manager.',
        ]);

        $channel->forceFill(['settings' => array_merge($channel->settings ?? [], ['catalog_id' => $validated['catalog_id']])])->save();

        return back()->with('success', 'Catalog ID saved.');
    }

    private function channel(Merchant $merchant): ?Channel
    {
        return Channel::where('merchant_id', $merchant->id)->where('platform', 'whatsapp')->where('is_active', true)->oldest()->first();
    }

    /**
     * Catalog items in the Batch API's field names. Products with variants
     * become one item per variant, grouped by the product.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function items(Merchant $merchant): array
    {
        $currency = $merchant->currency();
        $link = $merchant->business_slug ? route('storefront.show', $merchant->business_slug) : url('/');
        $items = [];
        $skipped = [];

        $products = $merchant->products()->where('is_active', true)
            ->with(['variants' => fn ($q) => $q->where('is_active', true)])->get();

        foreach ($products as $product) {
            if (! $product->image_url) {
                $skipped[] = "{$product->name}: add a photo first. Meta requires an image for every catalog item.";

                continue;
            }

            $base = [
                'title' => mb_substr($product->name, 0, 150),
                'description' => mb_substr($product->description ?: $product->name, 0, 9999),
                'image_link' => $product->image_url,
                'link' => $link,
                'condition' => 'new',
                'brand' => mb_substr((string) $merchant->business_name, 0, 100),
            ];
            $groupId = $product->sku ?: "nexus-{$product->id}";

            if ($product->variants->isEmpty()) {
                $items[] = $base + [
                    'id' => $groupId,
                    'price' => $this->price($product->price, $currency),
                    'availability' => ! $product->track_stock || $product->available > 0 ? 'in stock' : 'out of stock',
                ];

                continue;
            }

            foreach ($product->variants as $variant) {
                $items[] = array_merge($base, [
                    'id' => $variant->sku ?: "nexus-{$product->id}-{$variant->id}",
                    'item_group_id' => $groupId,
                    'title' => mb_substr("{$product->name} ({$variant->name})", 0, 150),
                    'price' => $this->price($variant->price ?? $product->price, $currency),
                    'availability' => ! $product->track_stock || $variant->available > 0 ? 'in stock' : 'out of stock',
                ]);
            }
        }

        return [$items, $skipped];
    }

    private function price(mixed $amount, string $currency): string
    {
        return number_format((float) $amount, 2, '.', '').' '.$currency;
    }
}
