<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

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

// Delivery of scheduled messages and follow-up sequences. Production runs
// `php artisan schedule:work` next to the web server (see docker/supervisord.conf).
Schedule::command('messages:send-scheduled')->everyMinute()->withoutOverlapping(10);
Schedule::command('followups:run')->everyFiveMinutes()->withoutOverlapping(30);
