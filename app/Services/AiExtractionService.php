<?php

namespace App\Services;

use App\Ai\OpenAiClient;
use App\Models\Message;
use Illuminate\Support\Facades\Validator;

class AiExtractionService
{
    /** Bump when the prompt or schema changes, so runs can be compared. */
    public const PROMPT_VERSION = 'extraction-2026-12-v3';

    public function __construct(private OpenAiClient $ai) {}

    /**
     * Extract order details from a customer message. Uses the AI model when
     * configured and the merchant has credits, with a strict JSON schema and
     * server-side validation; otherwise, or when the model's answer is
     * unusable, falls back to simple pattern matching.
     */
    public function extractOrderData(Message $message): void
    {
        $merchant = $message->conversation?->merchant;

        if (! OpenAiClient::configured() || ! $merchant || ! $merchant->canRunAiExtraction() || blank($message->body)) {
            $this->extractWithRegex($message);

            return;
        }

        $result = $this->ai->chat($merchant, 'extraction', (string) config('services.openai.extraction_model', 'gpt-4.1-nano'), self::PROMPT_VERSION, [
            ['role' => 'system', 'content' => $this->getSystemPrompt()],
            ['role' => 'user', 'content' => mb_substr((string) $message->body, 0, 4000)],
        ], [
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'order_extraction', 'strict' => true, 'schema' => self::schema()]],
            'temperature' => 0.1,
            'max_tokens' => 500,
        ], ['conversation_id' => $message->conversation_id, 'message_id' => $message->id]);

        if (! $result->ok()) {
            $this->extractWithRegex($message);

            return;
        }

        $data = $this->validated($result->content);
        if ($data === null) {
            $this->ai->invalid($result->run, 'The answer did not match the extraction schema.');
            $this->extractWithRegex($message);

            return;
        }

        // A valid answer used the provider, so it counts against the credits.
        $merchant->consumeAiCredits(1);

        if ($this->hasUsefulData($data)) {
            $message->update(['ai_extraction' => $data + ['source' => 'ai'], 'is_ai_processed' => true]);
        }
    }

    /** Fields an order cannot be shipped without. */
    public const REQUIRED_FOR_ORDER = ['customer_name', 'phone_number', 'city', 'street_address', 'product_intent'];

    /** Below this the model is unsure, and staff are asked to check closely. */
    public const CONFIDENT = 0.7;

    /**
     * Adds what Nexus works out itself, not the model: which order fields are
     * still missing, and whether staff must look closely before confirming.
     * Every AI order is a draft either way; nothing is ever confirmed by AI.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function annotate(array $data): array
    {
        $missing = array_values(array_filter(self::REQUIRED_FOR_ORDER,
            fn ($field) => empty($data[$field]) || $data[$field] === 'Unknown Product'));
        $confidence = isset($data['confidence']) ? (float) $data['confidence'] : null;

        return $data + [
            'missing_fields' => $missing,
            'requires_confirmation' => $missing !== [] || $confidence === null || $confidence < self::CONFIDENT,
        ];
    }

    /** JSON schema the model must follow (OpenAI structured outputs, strict mode). */
    public static function schema(): array
    {
        $text = ['type' => ['string', 'null']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['customer_name', 'phone_number', 'city', 'neighborhood', 'street_address', 'product_intent', 'variant', 'quantity', 'delivery_notes', 'has_order_intent', 'confidence'],
            'properties' => [
                'customer_name' => $text,
                'phone_number' => $text,
                'city' => $text,
                'neighborhood' => $text,
                'street_address' => $text,
                'product_intent' => $text,
                'variant' => $text,
                'quantity' => ['type' => ['integer', 'null']],
                'delivery_notes' => $text,
                'has_order_intent' => ['type' => 'boolean'],
                'confidence' => ['type' => ['number', 'null']],
            ],
        ];
    }

    /**
     * Never trust the model's output: check types and lengths, and drop
     * values that cannot be right.
     *
     * @return array<string, mixed>|null
     */
    public function validated(?string $json): ?array
    {
        $data = json_decode((string) $json, true);
        if (! is_array($data)) {
            return null;
        }

        $validator = Validator::make($data, [
            'customer_name' => 'present|nullable|string|max:120',
            'phone_number' => 'present|nullable|string|max:40',
            'city' => 'present|nullable|string|max:120',
            'neighborhood' => 'present|nullable|string|max:120',
            'street_address' => 'present|nullable|string|max:300',
            'product_intent' => 'present|nullable|string|max:200',
            'quantity' => 'present|nullable|integer',
            'has_order_intent' => 'required|boolean',
            'variant' => 'nullable|string|max:100',
            'delivery_notes' => 'nullable|string|max:500',
            'confidence' => 'nullable|numeric',
        ]);
        if ($validator->fails()) {
            return null;
        }

        $clean = collect($validator->validated() + ['variant' => null, 'delivery_notes' => null, 'confidence' => null])->map(fn ($v) => is_string($v) ? (trim($v) ?: null) : $v)->all();

        // A phone number needs at least six digits; quantities stay sensible.
        if ($clean['phone_number'] !== null && strlen(preg_replace('/\D+/', '', $clean['phone_number'])) < 6) {
            $clean['phone_number'] = null;
        }
        if ($clean['quantity'] !== null && ($clean['quantity'] < 1 || $clean['quantity'] > 100)) {
            $clean['quantity'] = null;
        }
        if ($clean['confidence'] !== null) {
            $clean['confidence'] = ($clean['confidence'] < 0 || $clean['confidence'] > 1) ? null : round((float) $clean['confidence'], 2);
        }

        return self::annotate($clean);
    }

    /**
     * Regex-based extraction fallback for when OpenAI is unavailable.
     */
    private function extractWithRegex(Message $message): void
    {
        $text = $message->body;
        $data = [];

        // Phone number extraction (Kosovo/Albanian format)
        if (preg_match('/\+?3[89]\d[\s\-]?\d{2}[\s\-]?\d{3}[\s\-]?\d{3}/', $text, $match)) {
            $data['phone_number'] = trim($match[0]);
        }
        if (preg_match('/04[3-9][\s\-]?\d{3}[\s\-]?\d{3}/', $text, $match)) {
            $data['phone_number'] = trim($match[0]);
        }

        // City extraction (common Kosovo cities)
        $cities = ['Prishtina', 'Pristina', 'Prishtinë', 'Prizren', 'Peja', 'Pejë', 'Gjilan', 'Ferizaj', 'Mitrovica', 'Mitrovicë', 'Gjakova', 'Gjakovë', 'Podujeva', 'Podujevë', 'Vushtrri', 'Suhareka', 'Suharekë', 'Rahovec', 'Drenas', 'Gllogovc', 'Lipjan', 'Malisheva', 'Malishevë', 'Kaçanik', 'Skenderaj', 'Viti', 'Deçan', 'Istog', 'Klinë', 'Fushë Kosovë'];
        foreach ($cities as $city) {
            if (stripos($text, $city) !== false) {
                // Normalize spelling
                $data['city'] = (strtolower($city) === 'pristina') ? 'Prishtina' : $city;
                break;
            }
        }

        // Address patterns (Albanian: rr., lagja, nr., ne, në, te, adresa)
        if (preg_match('/(?:rr\.?\s*|rruga\s+|adresa\s+|ne\s+|në\s+|te\s+|të\s+)([a-zA-Z\s]{4,30})(?:,|\.|\d|$)/iu', $text, $match)) {
            $street = trim($match[1]);
            // Ignore if it accidentally grabbed the city name or generic words
            if (! in_array(ucfirst(strtolower($street)), $cities) && ! str_starts_with(strtolower($street), 'kete numer')) {
                $data['street_address'] = $street;
            }
        }
        if (preg_match('/(?:lagja?\s+|lagjia\s+)([^\d,;\.]+)/iu', $text, $match)) {
            $data['neighborhood'] = trim($match[1]);
        }

        // Quantity extraction
        if (preg_match('/\b(?:du|dua|porosi|doj|want|buy|order|bon)\s+(\d{1,2})\b/iu', $text, $match)) {
            $data['quantity'] = (int) $match[1];
        }

        // Product intent (keywords including Albanian slang)
        $orderKeywords = ['dua', 'du', 'doj', 'porosi', 'order', 'want', 'buy', 'blerë', 'bli', 'bon'];
        foreach ($orderKeywords as $kw) {
            if (stripos($text, $kw) !== false) {
                // Try to extract 1-5 words after the keyword as the product name
                if (preg_match('/\b'.preg_quote($kw, '/').'\b\s+(?:\d{1,2}|a|an|një|nje|some|nji)?\s*([a-zA-Z\s]{3,25})(?:\.|\,|my address|$|ne\b|në\b|te\b|të\b|adres|rr\b)/iu', $text, $match)) {
                    $data['product_intent'] = trim($match[1]);
                } else {
                    $data['product_intent'] = 'Unknown Product';
                }
                break;
            }
        }

        if (! empty($data)) {
            $message->update([
                'ai_extraction' => self::annotate($data + ['source' => 'rules', 'confidence' => null]),
                'is_ai_processed' => true,
            ]);
        }
    }

    private function getSystemPrompt(): string
    {
        return <<<'PROMPT'
You are a backend data extraction engine for a Kosovo-based e-commerce platform.
Analyze the provided chat transcript and extract any relevant order and shipping details.
The conversation may be in Albanian, English, or a mix of both.

Return ONLY a valid JSON object. Do not include markdown formatting (like ```json), conversational text, or explanations. Use null for missing data.

Expected JSON Schema:
{
  "customer_name": "string or null",
  "phone_number": "string or null",
  "city": "string or null",
  "neighborhood": "string or null",
  "street_address": "string or null",
  "product_intent": "string describing what they want to buy, or null",
  "variant": "size, colour or other option they asked for, or null",
  "quantity": "number or null",
  "delivery_notes": "delivery preferences or other instructions (e.g. call before, after 17:00), or null",
  "has_order_intent": boolean,
  "confidence": "number from 0 to 1: how sure you are that the values above are right"
}

EXTRACTION RULES & HINTS:
- Product Intent: Capture the exact item the user wants, including colors, sizes, or types (e.g., "hoodie te zeza", "pantallona", "2 bluza te kuqe"). Do not use generic phrases like "Unknown Product" if they mentioned a specific clothing item.
- Street Address: Only extract actual physical locations for the address (e.g. "Rr. Agim Ramadani nr 5"). DO NOT extract product adjectives like colors ("zeza", "bardhe") as the street address!
- Albanian Address Patterns: "rr.", "rruga" = street; "lagja", "lagjia" = neighborhood; "nr." = number; "adresa" = address.
- Common Cities: Prishtina, Prizren, Peja, Gjilan, Ferizaj, Mitrovica, Gjakova, etc.
- Phone Numbers: Look for formats starting with +383, 00383, or local prefixes like 044, 049, 045, 048, 043, 046. Customers may write them with or without spaces (e.g., 044 123 456).
- Never guess. If a value is not written in the conversation, use null. Do not fill in a name, phone or address from general knowledge.
- Variant: sizes (S, M, L, XL, 38, 40), colours (e zeze = black, e bardhe = white, e kuqe = red) and similar options go in "variant", not in the address.
- Informal writing: customers write without diacritics ("ë" as "e", "ç" as "c"), with abbreviations ("nr", "rr", "tel") and spelling mistakes. Read them as meant.
- Confidence: lower it when the message is ambiguous, mixes several orders, or you had to interpret slang.
- Order Intent: Set "has_order_intent" to true ONLY if the customer explicitly indicates a desire to purchase or provides delivery details.
PROMPT;
    }

    private function hasUsefulData(array $data): bool
    {
        return ! empty(array_filter([
            $data['customer_name'] ?? null,
            $data['phone_number'] ?? null,
            $data['city'] ?? null,
            $data['street_address'] ?? null,
            $data['product_intent'] ?? null,
        ]));
    }
}
