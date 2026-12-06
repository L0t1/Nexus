<?php

namespace App\Jobs;

use App\Channels\ChannelApiException;
use App\Channels\ChannelRegistry;
use App\Enums\MessageStatus;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Scopes\MerchantScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Delivers one outbound message through the conversation's own channel.
 * There is no fallback to any platform-wide credential: a message that
 * cannot be sent with the merchant's channel is marked failed with the
 * reason, and the agent can retry it from the inbox.
 */
class SendOutboundMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(
        public Message $message,
        public Conversation $conversation,
    ) {}

    /** Exponential backoff for transient provider errors. */
    public function backoff(): array
    {
        return [15, 60, 300];
    }

    public function handle(ChannelRegistry $registry): void
    {
        $message = $this->message->fresh();
        if (! $message || $message->status !== MessageStatus::Queued->value) {
            return; // Already sent, cancelled or deleted.
        }

        $conversation = Conversation::withoutGlobalScope(MerchantScope::class)->with('contact')->find($this->conversation->id);
        $channel = $conversation?->channel_id ? Channel::withoutGlobalScope(MerchantScope::class)->find($conversation->channel_id) : null;

        if (! $conversation || ! $channel || $channel->merchant_id !== $conversation->merchant_id) {
            $this->fail($message, 'This conversation has no connected channel to send through.');

            return;
        }

        if (! $channel->is_active) {
            $this->fail($message, "{$channel->label} is disconnected. Reconnect it in Channels to send messages.");

            return;
        }

        $adapter = $registry->for($channel->platform);
        if (! $adapter || ! $adapter->canSend() || ! $conversation->contact) {
            $this->fail($message, 'Messages cannot be sent through this channel.');

            return;
        }

        try {
            $externalId = $adapter->send($channel, $conversation->contact, $message);
        } catch (ChannelApiException $e) {
            if ($e->reconnect) {
                $channel->markActionRequired($e->getMessage());
            }

            if ($e->permanent || $this->attempts() >= $this->tries) {
                $this->fail($message, $e->getMessage());

                return;
            }

            $message->forceFill(['error' => $e->getMessage()])->save();
            $this->release($this->backoff()[$this->attempts() - 1] ?? 300);

            return;
        }

        $message->forceFill([
            'status' => MessageStatus::Sent->value,
            'external_message_id' => $externalId ?? $message->external_message_id,
            'channel_id' => $channel->id,
            'error' => null,
        ])->save();

        $channel->markHealthy();
    }

    private function fail(Message $message, string $reason): void
    {
        $message->forceFill(['status' => MessageStatus::Failed->value, 'error' => mb_substr($reason, 0, 1000)])->save();

        Log::warning('Outbound message failed', ['message_id' => $message->id, 'reason' => $reason]);
    }
}
