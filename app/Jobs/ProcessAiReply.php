<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\AiChatService;
use App\Services\OutboundMessageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class ProcessAiReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 15;

    public function __construct(
        public Message $inboundMessage,
        public Conversation $conversation,
    ) {}

    public function handle(AiChatService $aiChat): void
    {
        $merchant = $this->conversation->merchant;

        if (! $merchant || ! $merchant->canSendAiReply()) {
            return;
        }

        // Per-conversation rate limit: max 3 AI replies per 60 seconds.
        // Protects against spam floods burning the merchant's monthly quota.
        $throttleKey = "ai_reply:conv:{$this->conversation->id}";
        if (! RateLimiter::attempt($throttleKey, 3, fn () => true, 60)) {
            Log::info('AI reply throttled (per-conversation limit)', [
                'conversation_id' => $this->conversation->id,
            ]);

            return;
        }

        $replyText = $aiChat->generateReply($this->inboundMessage, $this->conversation);

        if (! $replyText) {
            return;
        }

        app(OutboundMessageService::class)->send($this->conversation, $replyText, aiGenerated: true);

        // Count against the merchant's monthly quota
        $merchant->consumeAiCredits(1);

        Log::info('AI auto-reply dispatched', [
            'merchant_id' => $merchant->id,
            'conversation_id' => $this->conversation->id,
        ]);
    }
}
