<?php

namespace App\Jobs;

use App\Enums\OrderSource;
use App\Exceptions\OrderException;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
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
        $hasDraft = Order::withoutGlobalScopes()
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

        try {
            $orders->create($merchant, [
                'customer_name' => $extraction['customer_name'] ?? $this->conversation->contact?->name ?? 'Customer',
                'customer_phone' => $extraction['phone_number'] ?? $this->conversation->contact?->phone ?? '',
                'shipping_city' => $extraction['city'] ?? null,
                'shipping_neighborhood' => $extraction['neighborhood'] ?? null,
                'shipping_street' => $extraction['street_address'] ?? null,
                'contact_id' => $this->conversation->contact_id,
                'conversation_id' => $this->conversation->id,
                'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'qty' => max(1, min(100, (int) ($extraction['quantity'] ?? 1)))]],
                'idempotency_key' => 'ai-msg-'.$this->message->id,
                'ai_confidence' => [
                    'matched_product' => $product->name,
                    'product_intent' => $extraction['product_intent'] ?? null,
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

    /** Match the stated product to an active, in-stock catalogue product. */
    private function matchProduct(Merchant $merchant, ?string $intent): ?Product
    {
        $intent = mb_strtolower(trim((string) $intent));
        if ($intent === '') {
            return null;
        }

        $products = Product::withoutGlobalScopes()->where('merchant_id', $merchant->id)->sellable()->get();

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
