<?php

namespace App\Jobs;

use App\Enums\OrderSource;
use App\Exceptions\OrderException;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\MerchantScope;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Turns a complete AI extraction into a DRAFT order for staff to review.
 * Drafts hold no stock and do not use the monthly order quota; staff
 * confirm (or discard) them from the order page.
 */
class ProcessAiOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 5;

    public function __construct(
        public Message $message,
        public Conversation $conversation,
    ) {}

    public function handle(OrderService $orders): void
    {
        $extraction = $this->message->ai_extraction;

        if (! $extraction || ! ($extraction['has_order_intent'] ?? false) || ! $this->hasMinimumOrderData($extraction)) {
            return;
        }

        $merchant = $this->conversation->merchant;
        if (! $merchant) {
            return;
        }

        // One open AI draft per conversation at a time.
        $hasDraft = Order::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchant->id)
            ->where('conversation_id', $this->conversation->id)
            ->where('source', OrderSource::Ai->value)
            ->where('fulfillment_status', 'draft')
            ->exists();
        if ($hasDraft) {
            return;
        }

        $product = $this->matchProduct($merchant, $extraction['product_intent'] ?? null);
        if (! $product) {
            Log::info('AI order: no product match', ['merchant_id' => $merchant->id, 'message_id' => $this->message->id]);

            return;
        }

        $variant = $this->matchVariant($product, $extraction['variant'] ?? null);

        try {
            $orders->create($merchant, [
                'customer_name' => $extraction['customer_name'] ?? $this->conversation->contact->name ?? 'Customer',
                'customer_phone' => $extraction['phone_number'] ?? $this->conversation->contact->phone ?? '',
                'shipping_city' => $extraction['city'] ?? null,
                'shipping_neighborhood' => $extraction['neighborhood'] ?? null,
                'shipping_street' => $extraction['street_address'] ?? null,
                'shipping_notes' => isset($extraction['delivery_notes']) ? mb_substr((string) $extraction['delivery_notes'], 0, 500) : null,
                'contact_id' => $this->conversation->contact_id,
                'conversation_id' => $this->conversation->id,
                'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => max(1, min(100, (int) ($extraction['quantity'] ?? 1)))]],
                'idempotency_key' => 'ai-msg-'.$this->message->id,
                'ai_confidence' => [
                    'matched_product' => $product->name,
                    'product_intent' => $extraction['product_intent'] ?? null,
                    'variant' => $extraction['variant'] ?? null,
                    'matched_variant' => $variant?->name,
                    'confidence' => $extraction['confidence'] ?? null,
                    'missing_fields' => $extraction['missing_fields'] ?? [],
                    'message_id' => $this->message->id,
                ],
                'internal_notes' => 'Suggested by AI from the conversation. Check the details, then confirm.',
            ], OrderSource::Ai, null, confirm: false);
        } catch (OrderException $e) {
            Log::info('AI order: draft not created', ['reason' => $e->getMessage(), 'message_id' => $this->message->id]);
        }
    }

    private function hasMinimumOrderData(array $extraction): bool
    {
        return ! empty($extraction['customer_name'])
            && ! empty($extraction['phone_number'])
            && ! empty($extraction['city'])
            && ! empty($extraction['street_address'])
            && ! empty($extraction['product_intent'])
            && $extraction['product_intent'] !== 'Unknown Product';
    }

    /**
     * The option the customer named ("M", "e zeze"), among the product's
     * active options. No match leaves it for staff to choose on the draft.
     */
    private function matchVariant(Product $product, ?string $wanted): ?ProductVariant
    {
        $wanted = mb_strtolower(trim((string) $wanted));
        if ($wanted === '') {
            return null;
        }

        $variants = ProductVariant::withoutGlobalScope(MerchantScope::class)
            ->where('product_id', $product->id)->where('is_active', true)->get();
        $exact = $variants->first(fn ($v) => mb_strtolower($v->name) === $wanted);
        if ($exact) {
            return $exact;
        }
        $words = preg_split('/[\s\/,-]+/u', $wanted, -1, PREG_SPLIT_NO_EMPTY);
        $matches = $variants->filter(function ($v) use ($words) {
            $parts = preg_split('/[\s\/,-]+/u', mb_strtolower($v->name), -1, PREG_SPLIT_NO_EMPTY);

            return $parts !== [] && array_diff($parts, $words) === [];
        });

        // Only a single clear match; two candidates means staff decide.
        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** Match the stated product to an active, in-stock catalogue product. */
    private function matchProduct(Merchant $merchant, ?string $intent): ?Product
    {
        $intent = mb_strtolower(trim((string) $intent));
        if ($intent === '') {
            return null;
        }

        $products = Product::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)->sellable()->get();

        $best = null;
        $bestScore = 0.0;
        foreach ($products as $product) {
            $name = mb_strtolower($product->name);
            if ($name === $intent || str_contains($name, $intent) || str_contains($intent, $name)) {
                return $product;
            }
            similar_text($intent, $name, $percent);
            if ($percent >= 60.0 && $percent > $bestScore) {
                $bestScore = $percent;
                $best = $product;
            }
        }

        return $best;
    }
}
