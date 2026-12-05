<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Jobs\SendOutboundMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;

/**
 * Creates outbound messages and queues them for delivery. Used by the
 * inbox, scheduled messages, follow-ups, order notifications and AI replies
 * so every outbound message follows the same rules.
 */
class OutboundMessageService
{
    public function send(
        Conversation $conversation,
        ?string $body,
        ?User $user = null,
        string $type = 'text',
        ?array $media = null,
        bool $aiGenerated = false,
    ): Message {
        $hasChannel = $conversation->channel_id !== null && $conversation->platform !== 'manual';
        // Website chat replies are delivered when the widget fetches them.
        $storedOnly = $conversation->platform === 'webchat';

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'channel_id' => $conversation->channel_id,
            'contact_id' => $conversation->contact_id,
            'user_id' => $user?->id,
            'direction' => 'outbound',
            'type' => $type,
            'body' => $body,
            'media' => $media,
            'is_ai_generated' => $aiGenerated,
            // A manual conversation has no provider: the message is a record only.
            'status' => match (true) {
                $storedOnly => MessageStatus::Sent->value,
                $hasChannel => MessageStatus::Queued->value,
                default => MessageStatus::Logged->value,
            },
        ]);

        $conversation->updateLastMessage($message);

        if ($hasChannel && ! $storedOnly) {
            SendOutboundMessage::dispatch($message, $conversation)->afterCommit();
        }

        return $message;
    }

    /** Re-queue a failed message. */
    public function retry(Message $message): bool
    {
        if ($message->direction !== 'outbound' || $message->status !== MessageStatus::Failed->value) {
            return false;
        }

        $conversation = $message->conversation;
        if (! $conversation?->channel_id) {
            return false;
        }

        $message->forceFill(['status' => MessageStatus::Queued->value, 'error' => null])->save();
        SendOutboundMessage::dispatch($message, $conversation)->afterCommit();

        return true;
    }
}
