<?php

use App\Jobs\SendOutboundMessage;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Services\AiChatService;
use App\Services\AiExtractionService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ai:test', function () {
    $apiKey = config('services.openai.api_key');
    $model = config('services.openai.chat_model', 'gpt-4.1-mini');

    if (! $apiKey) {
        $this->error('OpenAI API Key is not configured in services.openai.api_key. Please check your .env file.');

        return;
    }

    $this->info('Starting OpenAI connection test...');
    $this->info("Using model: {$model}");
    $this->info('API Key: '.substr($apiKey, 0, 12).'...'.substr($apiKey, -4));

    try {
        $response = Http::withToken($apiKey)
            ->timeout(15)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => 'Hello! Please respond with exactly: "OpenAI API connection is working!"'],
                ],
                'temperature' => 0.5,
                'max_tokens' => 50,
            ]);

        if ($response->successful()) {
            $reply = trim($response->json('choices.0.message.content') ?? '');
            $this->info('Success! Response from OpenAI:');
            $this->comment($reply);
        } else {
            $this->error('API request failed with status: '.$response->status());
            $this->error('Response body: '.$response->body());
        }
    } catch (Exception $e) {
        $this->error('An exception occurred: '.$e->getMessage());
    }
})->purpose('Verify OpenAI API configuration and connectivity');

Artisan::command('ai:simulate-whatsapp {message} {--phone=123456789} {--name=Arbnora Krasniqi}', function ($message) {
    $phone = $this->option('phone');
    $name = $this->option('name');

    // 1. Get first merchant or abort
    $merchant = Merchant::first();
    if (! $merchant) {
        $this->error('No merchant found. Run db:seed.');

        return;
    }

    // 2. Enable AI on merchant if not enabled
    if (! $merchant->ai_enabled) {
        $merchant->update(['ai_enabled' => true]);
        $this->info("Enabled AI auto-reply on Merchant: {$merchant->business_name}");
    }

    // 3. Ensure a WhatsApp channel exists
    $phoneId = config('services.whatsapp.phone_id', '1154352031089085');
    $channel = Channel::where('platform', 'whatsapp')
        ->where('external_id', $phoneId)
        ->first();
    if (! $channel) {
        $channel = Channel::create([
            'merchant_id' => $merchant->id,
            'platform' => 'whatsapp',
            'external_id' => $phoneId,
            'label' => 'WhatsApp Business Test',
            'credentials' => [
                'whatsapp_token' => config('services.whatsapp.token'),
            ],
            'is_active' => true,
        ]);
        $this->info("Created default WhatsApp channel in DB for Phone ID: {$phoneId}");
    }

    // 4. Update merchant's meta_credentials if empty
    $creds = $merchant->meta_credentials ?? [];
    if (empty($creds['whatsapp_phone_id']) || empty($creds['whatsapp_token'])) {
        $merchant->update([
            'meta_credentials' => array_merge($creds, [
                'whatsapp_phone_id' => $phoneId,
                'whatsapp_token' => config('services.whatsapp.token'),
            ]),
        ]);
        $this->info('Updated merchant meta_credentials in DB');
    }

    // 5. Update merchant settings with some nice test info if default is empty
    $info = $merchant->settings['ai_business_info'] ?? [];
    if (empty($info['description'])) {
        $info = [
            'description' => 'A boutique fashion brand in Prishtina offering premium clothing, hoodies, and activewear.',
            'language' => 'auto',
            'greeting' => 'Hi! Welcome to Prishtina Style Shop.',
            'return_policy' => 'We accept returns within 14 days of delivery. Items must be unworn and in original packaging.',
            'shipping_info' => 'Free shipping in Prishtina. €3 flat rate for other cities in Kosovo.',
            'business_hours' => 'Monday - Saturday: 09:00 - 18:00',
            'faqs' => [
                ['q' => 'Where are you located?', 'a' => 'Our main store is at Rr. Agim Ramadani, Nr. 15, Prishtina.'],
                ['q' => 'Do you ship to Albania?', 'a' => 'Yes, shipping to Albania takes 2-4 business days for €5.'],
            ],
        ];
        $merchant->update([
            'settings' => array_merge($merchant->settings ?? [], [
                'ai_business_info' => $info,
            ]),
        ]);
        $this->info('Updated AI business profile settings with demo data.');
    }

    // 6. Find or create contact
    $contact = Contact::firstOrCreate(
        ['merchant_id' => $merchant->id, 'external_id' => $phone, 'platform' => 'whatsapp'],
        ['name' => $name, 'phone' => '+'.preg_replace('/[^0-9]/', '', $phone)]
    );

    // 7. Find or create conversation
    $conversation = Conversation::firstOrCreate(
        ['merchant_id' => $merchant->id, 'external_thread_id' => $phone],
        [
            'contact_id' => $contact->id,
            'channel_id' => $channel->id,
            'platform' => 'whatsapp',
            'status' => 'active',
        ]
    );

    // 8. Log the message in DB as inbound
    $inboundMessage = Message::create([
        'conversation_id' => $conversation->id,
        'contact_id' => $contact->id,
        'external_message_id' => 'wamid.'.Str::random(16),
        'direction' => 'inbound',
        'type' => 'text',
        'body' => $message,
        'status' => 'delivered',
    ]);

    $conversation->updateLastMessage($inboundMessage);

    $this->info("\n--- Incoming WhatsApp Message ---");
    $this->line("Sender: {$contact->name} ({$contact->phone})");
    $this->line("Message: \"{$message}\"");

    // 9. Run AI Extraction (sync)
    $this->info("\nRunning AI Extraction service...");
    $aiExtraction = app(AiExtractionService::class);
    $aiExtraction->extractOrderData($inboundMessage);
    $inboundMessage->refresh();

    $this->info('Extracted Data (JSON):');
    $this->line(json_encode($inboundMessage->ai_extraction, JSON_PRETTY_PRINT));

    // Check if order was created
    $order = Order::where('conversation_id', $conversation->id)->where('fulfillment_status', 'draft')->latest()->first();
    if ($order) {
        $this->info('Draft Order Created/Updated successfully!');
        $this->line('Order details: '.json_encode($order->items).' to '.$order->customer_name.' (City: '.$order->shipping_city.')');
    }

    // 10. Run AI Chat generation (sync)
    $this->info("\nGenerating AI Chat Reply...");
    $aiChat = app(AiChatService::class);
    $replyText = $aiChat->generateReply($inboundMessage, $conversation);

    if ($replyText) {
        $this->info('AI Reply Generated:');
        $this->comment($replyText);

        // Store outbound
        $outbound = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'direction' => 'outbound',
            'type' => 'text',
            'body' => $replyText,
            'status' => 'sent',
            'is_ai_generated' => true,
        ]);
        $conversation->updateLastMessage($outbound);

        // Try sending via WhatsApp outbound (if credentials valid)
        $this->info("\nAttempting to send outbound message via WhatsApp Cloud API...");
        try {
            $sender = new SendOutboundMessage($outbound, $conversation);
            $sender->handle();
            $this->info('WhatsApp API call successful! Status: delivered');
        } catch (Exception $e) {
            $this->error('WhatsApp API call failed (this is expected if WHATSAPP_TOKEN/PHONE_ID are invalid or expired):');
            $this->error($e->getMessage());
        }
    } else {
        $this->error('AI Chat failed to generate a reply.');
    }
})->purpose('Simulate a WhatsApp message reception, run AI extraction/chat generation, and dispatch outbound WhatsApp response');
