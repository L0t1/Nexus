<?php

namespace App\Services;

use App\Ai\OpenAiClient;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;

class AiChatService
{
    /** Bump when the prompt changes, so runs can be compared. */
    public const PROMPT_VERSION = 'reply-2026-12-v2';

    private const MAX_REPLY_CHARS = 1500;

    public function __construct(private OpenAiClient $ai) {}

    /**
     * Generate an AI reply to an inbound customer message: sent automatically
     * ('reply') or shown to an agent as an editable draft ('suggestion').
     * Returns the text, or null when the AI is not configured, fails, or
     * answers with something that should not reach a customer.
     */
    public function generateReply(Message $inboundMessage, Conversation $conversation, string $purpose = 'reply'): ?string
    {
        $merchant = $conversation->merchant;
        if (! OpenAiClient::configured() || ! $merchant) {
            return null;
        }

        $result = $this->ai->chat($merchant, $purpose, (string) config('services.openai.chat_model', 'gpt-4.1-mini'), self::PROMPT_VERSION,
            array_merge([['role' => 'system', 'content' => $this->buildSystemPrompt($merchant)]], $this->buildMessageHistory($conversation, $inboundMessage)),
            ['temperature' => 0.6, 'max_tokens' => 400],
            ['conversation_id' => $conversation->id, 'message_id' => $inboundMessage->id],
        );

        if (! $result->ok()) {
            return null;
        }

        $reply = trim($result->content);
        if ($result->run->output_tokens >= 400 || mb_strlen($reply) > self::MAX_REPLY_CHARS) {
            // Cut off mid-sentence: better to let a person answer.
            $this->ai->invalid($result->run, 'The reply was too long or cut off.');

            return null;
        }

        return $reply;
    }

    // ─── Private helpers ──────────────────────────────────────────────────────

    private function buildSystemPrompt(Merchant $merchant): string
    {
        $info = $merchant->settings['ai_business_info'] ?? [];

        $businessName = $merchant->business_name;
        $description = $info['description'] ?? 'An online business.';
        $language = $info['language'] ?? 'auto';
        $greeting = $info['greeting'] ?? '';
        $returnPolicy = $info['return_policy'] ?? '';
        $shippingInfo = $info['shipping_info'] ?? '';
        $businessHours = $info['business_hours'] ?? '';
        $faqs = $info['faqs'] ?? [];

        // ── Active products list ──────────────────────────────────────────────
        $products = $merchant->products()
            ->where('is_active', true)
            ->select(['id', 'name', 'sku', 'price', 'stock', 'reserved', 'track_stock', 'description', 'image_path'])
            ->orderBy('name')
            ->get();

        $productLines = $products->map(function ($p) {
            $stock = ! $p->track_stock ? 'available' : ($p->available > 0 ? "in stock ({$p->available})" : 'OUT OF STOCK');
            $desc = $p->description ? " — {$p->description}" : '';

            return "- {$p->name} (SKU: {$p->sku}) | Price: {$p->price} | {$stock}{$desc}";
        })->join("\n");

        // ── FAQ block ─────────────────────────────────────────────────────────
        $faqBlock = '';
        if (! empty($faqs)) {
            $faqLines = collect($faqs)->map(fn ($faq) => "Q: {$faq['q']}\nA: {$faq['a']}")->join("\n\n");
            $faqBlock = "\n\nFREQUENTLY ASKED QUESTIONS:\n{$faqLines}";
        }

        // ── Language instruction ──────────────────────────────────────────────
        $langInstruction = match ($language) {
            'en' => 'Always respond in English.',
            'sq' => 'Always respond in Albanian (Shqip). You MUST think and compose your reply directly in Albanian as a native speaker would — do NOT mentally draft in English and translate. Use natural Albanian phrasing, idioms, and sentence structure.',
            default => 'Detect the customer\'s language from their message and respond in the same language. Support Albanian and English. When responding in Albanian, you MUST think and compose your reply directly in Albanian as a native speaker would — do NOT mentally draft in English and translate. Use natural Albanian phrasing, idioms, and sentence structure. When responding in English, write naturally in English.',
        };

        $policyBlock = '';
        if ($returnPolicy) {
            $policyBlock .= "\nReturn Policy: {$returnPolicy}";
        }
        if ($shippingInfo) {
            $policyBlock .= "\nShipping: {$shippingInfo}";
        }
        if ($businessHours) {
            $policyBlock .= "\nBusiness Hours: {$businessHours}";
        }

        $greetingNote = $greeting ? "\nDefault greeting: {$greeting}" : '';

        $productsBlock = $productLines
            ? "\n\nAVAILABLE PRODUCTS:\n{$productLines}"
            : "\n\nNo products are currently listed.";

        return <<<PROMPT
ROLE: 
You are the AI customer support assistant for "{$businessName}". Your primary goal is to assist customers, answer questions, and seamlessly collect accurate order details for fulfillment.

BUSINESS CONTEXT:
{$description}
{$policyBlock}
{$productsBlock}
{$faqBlock}
{$greetingNote}

TONE & STYLE:
- {$langInstruction}
- Maintain a courteous, helpful, and strictly professional tone. 
- Keep replies concise (maximum 3 short paragraphs).
- STRICT CONSTRAINT: Do NOT use emojis under any circumstances, even if the user includes them.

CORE DIRECTIVES:
- INVENTORY RULES: Only offer products explicitly listed as IN STOCK in the context above. If a user requests an OUT OF STOCK item, apologize and suggest an available alternative. Do not hallucinate prices, products, or availability.
- KNOWLEDGE BOUNDARIES: If asked about a topic not covered in your instructions or context, politely state that you do not have that information and will pass the query to the human team. 
- SYSTEM LIMITATIONS: You are a chat assistant. Do not promise actions outside of this interface (e.g., do not claim you have shipped the item yourself).

ORDER DATA EXTRACTION PROTOCOL:
When a customer expresses intent to purchase, you must gather the following four details for logistics processing:
1. Full Name
2. Phone Number
3. City
4. Complete Delivery Address

- If any of these details are missing from the conversation, politely ask the customer to provide the specific missing information.
- Do not overwhelm the customer; ask for missing details naturally.
- ONCE COMPLETE: When the customer has confirmed their product choice and provided all four details, you must confirm receipt. Say: "Thank you. I have collected your details and forwarded your order to our team for processing."
PROMPT;
    }

    /**
     * Build the conversation history array for the OpenAI messages payload.
     * We take the last 8 messages (excluding the current one) to give context.
     */
    private function buildMessageHistory(Conversation $conversation, Message $currentMessage): array
    {
        $previous = $conversation->messages()
            ->where('id', '!=', $currentMessage->id)
            ->whereNotNull('body')
            ->latest()
            ->take(8)
            ->get()
            ->reverse()
            ->values();

        $history = $previous->map(function (Message $msg) {
            return [
                'role' => $msg->direction === 'inbound' ? 'user' : 'assistant',
                'content' => mb_substr((string) $msg->body, 0, 2000),
            ];
        })->toArray();

        // Append the current inbound message
        $history[] = [
            'role' => 'user',
            'content' => mb_substr((string) $currentMessage->body, 0, 4000),
        ];

        return $history;
    }
}
