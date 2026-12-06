<?php

namespace App\Ai;

use App\Models\AiRun;
use App\Models\Merchant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The one place Nexus calls the OpenAI Chat Completions API. Every call is
 * recorded as an AiRun with its purpose, model, prompt version, token usage,
 * estimated cost and outcome, whether it succeeded or not.
 */
class OpenAiClient
{
    public static function configured(): bool
    {
        return filled(config('services.openai.api_key'));
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options  extra request fields (response_format, temperature, max_tokens)
     * @param  array{conversation_id?: ?int, message_id?: ?int}  $context
     */
    public function chat(Merchant $merchant, string $purpose, string $model, string $promptVersion, array $messages, array $options = [], array $context = []): AiResult
    {
        $run = new AiRun([
            'merchant_id' => $merchant->id,
            'conversation_id' => $context['conversation_id'] ?? null,
            'message_id' => $context['message_id'] ?? null,
            'purpose' => $purpose,
            'provider' => 'openai',
            'model' => $model,
            'prompt_version' => $promptVersion,
            'status' => 'failed',
        ]);

        $started = hrtime(true);
        $content = null;

        try {
            $response = Http::withToken((string) config('services.openai.api_key'))
                ->timeout(20)
                ->post('https://api.openai.com/v1/chat/completions', ['model' => $model, 'messages' => $messages] + $options);

            $run->latency_ms = (int) ((hrtime(true) - $started) / 1_000_000);
            $run->input_tokens = (int) $response->json('usage.prompt_tokens', 0);
            $run->output_tokens = (int) $response->json('usage.completion_tokens', 0);
            $run->cost_usd = self::cost($model, $run->input_tokens, $run->output_tokens);

            if ($response->successful()) {
                $text = $response->json('choices.0.message.content');
                if (is_string($text) && trim($text) !== '' && $response->json('choices.0.finish_reason') !== 'content_filter') {
                    $content = trim($text);
                    $run->status = 'succeeded';
                } else {
                    $run->error = 'The model returned no usable content ('.($response->json('choices.0.finish_reason') ?? 'unknown').').';
                }
            } else {
                $run->error = mb_substr('HTTP '.$response->status().': '.($response->json('error.message') ?? $response->body()), 0, 500);
            }
        } catch (ConnectionException $e) {
            $run->latency_ms = (int) ((hrtime(true) - $started) / 1_000_000);
            $run->error = mb_substr('Could not reach OpenAI: '.$e->getMessage(), 0, 500);
        }

        $run->save();

        return new AiResult($run, $content);
    }

    /** Mark a run whose output failed validation. */
    public function invalid(AiRun $run, string $reason): void
    {
        $run->forceFill(['status' => 'invalid', 'error' => mb_substr($reason, 0, 500)])->save();
    }

    /** Estimated cost in USD from config/ai.php prices, or null when the model has no price there. */
    public static function cost(string $model, int $input, int $output): ?float
    {
        $price = config('ai.prices', [])[$model] ?? null; // model names contain dots
        if (! is_array($price)) {
            return null;
        }

        return round(($input * $price['input'] + $output * $price['output']) / 1_000_000, 6);
    }
}
